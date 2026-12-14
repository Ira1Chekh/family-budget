<?php

declare(strict_types=1);

namespace App\Tests\Budgets\Domain;

use App\Budgets\Domain\Entities\Budget;
use App\Budgets\Domain\Events\BudgetConsumptionRecorded;
use App\Budgets\Domain\Events\BudgetDefined;
use App\Budgets\Domain\Events\BudgetExceeded;
use App\Budgets\Domain\Events\BudgetNoLongerExceeded;
use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Budget::rehydrate(events) must reach the same state as the live aggregate that produced those events.
 */
final class BudgetEventSourcingTest extends TestCase
{
    /**
     * A call sequence on the aggregate: ['define', limit], ['spend', amount], ['set', limit].
     *
     * @return iterable<string, array{list<array{string, string}>}>
     */
    public static function scenarios(): iterable
    {
        yield 'only defined' => [[['define', '100']]];
        yield 'spending under the limit' => [[['define', '100'], ['spend', '40'], ['spend', '60']]];
        yield 'overspend' => [[['define', '100'], ['spend', '70'], ['spend', '40'], ['spend', '5']]];
        yield 'raise the limit after overspend' => [[['define', '100'], ['spend', '150'], ['set', '200']]];
        yield 'lower the limit below spent' => [[['define', '100'], ['spend', '80'], ['set', '50']]];
        yield 'second crossing after redefinition' => [[['define', '100'], ['spend', '110'], ['set', '200'], ['spend', '100']]];
        yield 'raise the limit exactly to spent' => [[['define', '100'], ['spend', '150'], ['set', '150']]];
        yield 'redefinition that stays over budget' => [[['define', '100'], ['spend', '150'], ['set', '120']]];
        yield 'lower, then raise the limit' => [[['define', '100'], ['spend', '80'], ['set', '50'], ['set', '100']]];
        yield 'limit equal to spent without overspend' => [[['define', '100'], ['spend', '60'], ['set', '60']]];
    }

    /**
     * @param list<array{string, string}> $calls
     */
    #[DataProvider('scenarios')]
    public function testRehydrateReachesTheSameStateAsTheLiveAggregate(array $calls): void
    {
        $live = self::play($calls);

        $replayed = Budget::rehydrate(self::stored($live->getDomainEvents()));

        self::assertSame($live->budgetId()->toString(), $replayed->budgetId()->toString());
        self::assertTrue($replayed->period()->equals($live->period()));
        self::assertSame($live->limitAmount()->amount(), $replayed->limitAmount()->amount());
        self::assertSame($live->amountSpent()->amount(), $replayed->amountSpent()->amount());
        self::assertSame($live->isOverBudget(), $replayed->isOverBudget());
        self::assertSame(count($live->getDomainEvents()), $replayed->version());
        // A loaded aggregate has no new events to save
        self::assertSame([], $replayed->getDomainEvents());
    }

    public function testRehydrateFromAHandWrittenStream(): void
    {
        [$id, $period, $at] = [BudgetId::generate(), new Period(2026, 5), new \DateTimeImmutable()];

        $budget = Budget::rehydrate(self::stored([
            new BudgetDefined($id, $period, Money::fromString('1000'), $at),
            new BudgetConsumptionRecorded($id, $period, Money::fromString('600'), $at),
            new BudgetConsumptionRecorded($id, $period, Money::fromString('500'), $at),
            new BudgetExceeded($id, $period, Money::fromString('100'), $at),
        ]));

        self::assertSame('1000.0000', $budget->limitAmount()->amount());
        self::assertSame('1100.0000', $budget->amountSpent()->amount());
        self::assertTrue($budget->isOverBudget());
        self::assertSame(4, $budget->version());
    }

    // overBudget belongs to BudgetExceeded: a consumption alone does not set it, even past the limit
    public function testConsumptionDoesNotSetTheFlagAndExceededDoesNotChangeSpent(): void
    {
        [$id, $period, $at] = [BudgetId::generate(), new Period(2026, 5), new \DateTimeImmutable()];
        $defined = new BudgetDefined($id, $period, Money::fromString('100'), $at);
        $consumed = new BudgetConsumptionRecorded($id, $period, Money::fromString('150'), $at);

        $withoutExceeded = Budget::rehydrate(self::stored([$defined, $consumed]));
        self::assertSame('150.0000', $withoutExceeded->amountSpent()->amount());
        self::assertFalse($withoutExceeded->isOverBudget());

        $withExceeded = Budget::rehydrate(self::stored([$defined, $consumed, new BudgetExceeded($id, $period, Money::fromString('50'), $at)]));
        self::assertSame('150.0000', $withExceeded->amountSpent()->amount());
        self::assertTrue($withExceeded->isOverBudget());
    }

    // T09: BudgetDefined never touches the flag; only BudgetExceeded / BudgetNoLongerExceeded do
    public function testRedefinitionDoesNotTouchTheFlag(): void
    {
        [$id, $period, $at] = [BudgetId::generate(), new Period(2026, 5), new \DateTimeImmutable()];
        $overspent = [
            new BudgetDefined($id, $period, Money::fromString('100'), $at),
            new BudgetConsumptionRecorded($id, $period, Money::fromString('150'), $at),
            new BudgetExceeded($id, $period, Money::fromString('50'), $at),
        ];

        $raisedWithoutEvent = Budget::rehydrate(self::stored([...$overspent, new BudgetDefined($id, $period, Money::fromString('500'), $at)]));
        self::assertTrue($raisedWithoutEvent->isOverBudget());
        self::assertSame('150.0000', $raisedWithoutEvent->amountSpent()->amount());

        $lowered = [
            new BudgetDefined($id, $period, Money::fromString('100'), $at),
            new BudgetConsumptionRecorded($id, $period, Money::fromString('80'), $at),
            new BudgetDefined($id, $period, Money::fromString('50'), $at),
        ];
        self::assertFalse(Budget::rehydrate(self::stored($lowered))->isOverBudget());
    }

    public function testNoLongerExceededClearsTheFlagAndKeepsSpent(): void
    {
        [$id, $period, $at] = [BudgetId::generate(), new Period(2026, 5), new \DateTimeImmutable()];

        $budget = Budget::rehydrate(self::stored([
            new BudgetDefined($id, $period, Money::fromString('100'), $at),
            new BudgetConsumptionRecorded($id, $period, Money::fromString('150'), $at),
            new BudgetExceeded($id, $period, Money::fromString('50'), $at),
            new BudgetDefined($id, $period, Money::fromString('200'), $at),
            new BudgetNoLongerExceeded($id, $period, $at),
        ]));

        self::assertFalse($budget->isOverBudget());
        self::assertSame('150.0000', $budget->amountSpent()->amount());
        self::assertSame('200.0000', $budget->limitAmount()->amount());
        self::assertSame(5, $budget->version());
    }

    public function testRehydrateWithoutEventsIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Budget::rehydrate([]);
    }

    /**
     * @param list<array{string, string}> $calls
     */
    private static function play(array $calls): Budget
    {
        $period = new Period(2026, 5);
        $budget = null;
        foreach ($calls as [$command, $amount]) {
            $money = Money::fromString($amount);
            match ($command) {
                'define' => $budget = Budget::define($period, $money),
                'spend' => $budget?->recordSpending($money),
                'set' => $budget?->setBudget($period, $money),
            };
        }
        self::assertInstanceOf(Budget::class, $budget);

        return $budget;
    }

    /**
     * @param list<DomainEvent> $events
     * @return list<StoredEvent>
     */
    private static function stored(array $events): array
    {
        $stored = [];
        foreach ($events as $i => $event) {
            $stored[] = new StoredEvent($event, $i + 1, $event->occurredAt());
        }

        return $stored;
    }
}
