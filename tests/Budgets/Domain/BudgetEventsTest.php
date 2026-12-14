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
use App\Shared\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The three Budget events: documented fields, immutable plain data carriers, and the audit order
 * BudgetConsumptionRecorded -> BudgetExceeded when spending crosses the limit.
 */
final class BudgetEventsTest extends TestCase
{
    public function testBudgetDefinedCarriesItsFields(): void
    {
        $id = BudgetId::generate();
        $at = new \DateTimeImmutable('2026-05-10 12:00:00');

        $event = new BudgetDefined($id, new Period(2026, 5), Money::fromString('1000'), $at);

        self::assertSame($id, $event->budgetId());
        self::assertSame('2026-05', $event->period()->toString());
        self::assertSame('1000.0000', $event->limitAmount()->amount());
        self::assertSame($at, $event->occurredAt());
    }

    public function testBudgetConsumptionRecordedCarriesItsFields(): void
    {
        $id = BudgetId::generate();
        $at = new \DateTimeImmutable('2026-05-10 12:00:00');

        $event = new BudgetConsumptionRecorded($id, new Period(2026, 5), Money::fromString('150'), $at);

        self::assertSame($id, $event->budgetId());
        self::assertSame('2026-05', $event->period()->toString());
        self::assertSame('150.0000', $event->amount()->amount());
        self::assertSame($at, $event->occurredAt());
    }

    public function testBudgetExceededCarriesItsFields(): void
    {
        $id = BudgetId::generate();
        $at = new \DateTimeImmutable('2026-05-10 12:00:00');

        $event = new BudgetExceeded($id, new Period(2026, 5), Money::fromString('20'), $at);

        self::assertSame($id, $event->budgetId());
        self::assertSame('2026-05', $event->period()->toString());
        self::assertSame('20.0000', $event->amountOver()->amount());
        self::assertSame($at, $event->occurredAt());
    }

    public function testBudgetNoLongerExceededCarriesItsFields(): void
    {
        $id = BudgetId::generate();
        $at = new \DateTimeImmutable('2026-05-10 12:00:00');

        $event = new BudgetNoLongerExceeded($id, new Period(2026, 5), $at);

        self::assertSame($id, $event->budgetId());
        self::assertSame('2026-05', $event->period()->toString());
        self::assertSame($at, $event->occurredAt());
    }

    /**
     * @return iterable<string, array{class-string, list<string>}>
     */
    public static function events(): iterable
    {
        yield 'BudgetDefined' => [BudgetDefined::class, ['budgetId', 'period', 'limitAmount', 'occurredAt']];
        yield 'BudgetConsumptionRecorded' => [BudgetConsumptionRecorded::class, ['budgetId', 'period', 'amount', 'occurredAt']];
        yield 'BudgetExceeded' => [BudgetExceeded::class, ['budgetId', 'period', 'amountOver', 'occurredAt']];
        yield 'BudgetNoLongerExceeded' => [BudgetNoLongerExceeded::class, ['budgetId', 'period', 'occurredAt']];
    }

    /**
     * Stable shape: exactly the documented fields, in this order. Immutable: a final readonly class.
     * Plain data: only value objects and a date, no aggregates, repositories or framework types.
     *
     * @param class-string $class
     * @param list<string> $fields
     */
    #[DataProvider('events')]
    public function testEventIsAnImmutablePlainRecordWithTheDocumentedShape(string $class, array $fields): void
    {
        $reflection = new \ReflectionClass($class);

        self::assertTrue($reflection->implementsInterface(DomainEvent::class));
        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());
        self::assertSame('App\Budgets\Domain\Events', $reflection->getNamespaceName());

        $parameters = $reflection->getConstructor()?->getParameters() ?? [];
        self::assertSame($fields, array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $parameters));

        $allowedTypes = [BudgetId::class, Period::class, Money::class, \DateTimeImmutable::class];
        foreach ($parameters as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            self::assertContains($type->getName(), $allowedTypes, sprintf('%s::$%s', $class, $parameter->getName()));
        }
    }

    public function testCrossingTheLimitRecordsConsumptionThenExceeded(): void
    {
        $period = new Period(2026, 5);
        $budget = Budget::define($period, Money::fromString('100'));
        $budget->recordSpending(Money::fromString('60'));
        $budget->recordSpending(Money::fromString('60'));

        $events = $budget->getDomainEvents();

        self::assertSame(
            [BudgetDefined::class, BudgetConsumptionRecorded::class, BudgetConsumptionRecorded::class, BudgetExceeded::class],
            array_map(static fn (DomainEvent $e): string => $e::class, $events),
        );

        $exceeded = $events[3];
        self::assertInstanceOf(BudgetExceeded::class, $exceeded);
        self::assertSame('20.0000', $exceeded->amountOver()->amount());
        // Every event carries the budget id and the period (the projection key)
        foreach ($events as $event) {
            self::assertSame($budget->budgetId()->toString(), $event->budgetId()->toString());
            self::assertTrue($event->period()->equals($period));
        }
    }
}
