<?php

declare(strict_types=1);

namespace App\Tests\CategoryBudgets\Domain;

use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Events\CategoryBudgetExceeded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetNoLongerExceeded;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CategoryBudget::rehydrate(events) must reach the same state as the live aggregate that produced those events.
 */
final class CategoryBudgetEventSourcingTest extends TestCase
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

        $replayed = CategoryBudget::rehydrate(self::stored($live->getDomainEvents()));

        self::assertTrue($replayed->categoryId()->equals($live->categoryId()));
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
        [$categoryId, $period, $at] = [CategoryId::generate(), new Period(2026, 5), new \DateTimeImmutable()];

        $budget = CategoryBudget::rehydrate(self::stored([
            new CategoryBudgetDefined($period, $categoryId, Money::fromString('1000'), $at),
            new CategoryBudgetConsumptionRecorded($period, $categoryId, Money::fromString('600'), Money::fromString('600'), $at),
            new CategoryBudgetConsumptionRecorded($period, $categoryId, Money::fromString('500'), Money::fromString('1100'), $at),
            new CategoryBudgetExceeded($period, $categoryId, Money::fromString('100'), $at),
        ]));

        self::assertTrue($budget->categoryId()->equals($categoryId));
        self::assertSame('1000.0000', $budget->limitAmount()->amount());
        self::assertSame('1100.0000', $budget->amountSpent()->amount());
        self::assertTrue($budget->isOverBudget());
        self::assertSame(4, $budget->version());
    }

    // overBudget belongs to CategoryBudgetExceeded: a consumption alone does not set it, even past the limit
    public function testConsumptionDoesNotSetTheFlagAndExceededDoesNotChangeSpent(): void
    {
        [$categoryId, $period, $at] = [CategoryId::generate(), new Period(2026, 5), new \DateTimeImmutable()];
        $defined = new CategoryBudgetDefined($period, $categoryId, Money::fromString('100'), $at);
        $consumed = new CategoryBudgetConsumptionRecorded($period, $categoryId, Money::fromString('150'), Money::fromString('150'), $at);

        $withoutExceeded = CategoryBudget::rehydrate(self::stored([$defined, $consumed]));
        self::assertSame('150.0000', $withoutExceeded->amountSpent()->amount());
        self::assertFalse($withoutExceeded->isOverBudget());

        $withExceeded = CategoryBudget::rehydrate(self::stored([$defined, $consumed, new CategoryBudgetExceeded($period, $categoryId, Money::fromString('50'), $at)]));
        self::assertSame('150.0000', $withExceeded->amountSpent()->amount());
        self::assertTrue($withExceeded->isOverBudget());
    }

    // T09: CategoryBudgetDefined never touches the flag; only CategoryBudgetExceeded / CategoryBudgetNoLongerExceeded do
    public function testRedefinitionDoesNotTouchTheFlag(): void
    {
        [$categoryId, $period, $at] = [CategoryId::generate(), new Period(2026, 5), new \DateTimeImmutable()];
        $overspent = [
            new CategoryBudgetDefined($period, $categoryId, Money::fromString('100'), $at),
            new CategoryBudgetConsumptionRecorded($period, $categoryId, Money::fromString('150'), Money::fromString('150'), $at),
            new CategoryBudgetExceeded($period, $categoryId, Money::fromString('50'), $at),
        ];

        $raisedWithoutEvent = CategoryBudget::rehydrate(self::stored([...$overspent, new CategoryBudgetDefined($period, $categoryId, Money::fromString('500'), $at)]));
        self::assertTrue($raisedWithoutEvent->isOverBudget());
        self::assertSame('150.0000', $raisedWithoutEvent->amountSpent()->amount());

        $lowered = [
            new CategoryBudgetDefined($period, $categoryId, Money::fromString('100'), $at),
            new CategoryBudgetConsumptionRecorded($period, $categoryId, Money::fromString('80'), Money::fromString('80'), $at),
            new CategoryBudgetDefined($period, $categoryId, Money::fromString('50'), $at),
        ];
        self::assertFalse(CategoryBudget::rehydrate(self::stored($lowered))->isOverBudget());
    }

    public function testNoLongerExceededClearsTheFlagAndKeepsSpent(): void
    {
        [$categoryId, $period, $at] = [CategoryId::generate(), new Period(2026, 5), new \DateTimeImmutable()];

        $budget = CategoryBudget::rehydrate(self::stored([
            new CategoryBudgetDefined($period, $categoryId, Money::fromString('100'), $at),
            new CategoryBudgetConsumptionRecorded($period, $categoryId, Money::fromString('150'), Money::fromString('150'), $at),
            new CategoryBudgetExceeded($period, $categoryId, Money::fromString('50'), $at),
            new CategoryBudgetDefined($period, $categoryId, Money::fromString('200'), $at),
            new CategoryBudgetNoLongerExceeded($period, $categoryId, $at),
        ]));

        self::assertFalse($budget->isOverBudget());
        self::assertSame('150.0000', $budget->amountSpent()->amount());
        self::assertSame('200.0000', $budget->limitAmount()->amount());
        self::assertSame(5, $budget->version());
    }

    public function testRehydrateWithoutEventsIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CategoryBudget::rehydrate([]);
    }

    /**
     * @param list<array{string, string}> $calls
     */
    private static function play(array $calls): CategoryBudget
    {
        $period = new Period(2026, 5);
        $categoryId = CategoryId::generate();
        $budget = null;
        foreach ($calls as [$command, $amount]) {
            $money = Money::fromString($amount);
            match ($command) {
                'define' => $budget = CategoryBudget::define($period, $categoryId, $money),
                'spend' => $budget?->recordSpending($money),
                'set' => $budget?->setBudget($period, $categoryId, $money),
            };
        }
        self::assertInstanceOf(CategoryBudget::class, $budget);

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
