<?php

declare(strict_types=1);

namespace App\Tests\Budgets\Domain;

use App\Budgets\Domain\Entities\Budget;
use App\Budgets\Domain\Events\BudgetConsumptionRecorded;
use App\Budgets\Domain\Events\BudgetDefined;
use App\Budgets\Domain\Events\BudgetExceeded;
use App\Budgets\Domain\Events\BudgetNoLongerExceeded;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\Money;
use PHPUnit\Framework\TestCase;

/**
 * Pure unit tests of the Budget Aggregate invariants (T01: overspend is allowed and flagged;
 * T09: a redefinition that flips the over-budget state records BudgetExceeded / BudgetNoLongerExceeded).
 */
final class BudgetAggregateTest extends TestCase
{
    public function testDefineEmitsBudgetDefined(): void
    {
        $budget = Budget::define(new Period(2026, 5), Money::fromString('100'));

        $events = $budget->getDomainEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(BudgetDefined::class, $events[0]);
        self::assertSame('100.0000', $events[0]->limitAmount()->amount());
        self::assertSame('0.0000', $budget->amountSpent()->amount());
        self::assertFalse($budget->isOverBudget());
    }

    public function testSpendingWithinLimitDoesNotExceed(): void
    {
        $budget = Budget::define(new Period(2026, 5), Money::fromString('100'));
        $budget->clearDomainEvents();

        $budget->recordSpending(Money::fromString('100'));

        self::assertSame([BudgetConsumptionRecorded::class], self::types($budget->getDomainEvents()));
        self::assertFalse($budget->isOverBudget());
    }

    public function testCrossingTheLimitAllowsTheSpendAndRaisesExceededAfterConsumption(): void
    {
        $budget = Budget::define(new Period(2026, 5), Money::fromString('100'));
        $budget->recordSpending(Money::fromString('80'));
        $budget->clearDomainEvents();

        $budget->recordSpending(Money::fromString('30.50'));

        $events = $budget->getDomainEvents();
        self::assertSame([BudgetConsumptionRecorded::class, BudgetExceeded::class], self::types($events));
        self::assertSame('10.5000', $events[1]->amountOver()->amount());
        self::assertSame('110.5000', $budget->amountSpent()->amount());
        self::assertTrue($budget->isOverBudget());
    }

    public function testExceededFiresOncePerCrossing(): void
    {
        $budget = Budget::define(new Period(2026, 5), Money::fromString('100'));
        $budget->recordSpending(Money::fromString('150'));
        $budget->clearDomainEvents();

        $budget->recordSpending(Money::fromString('10'));

        self::assertSame([BudgetConsumptionRecorded::class], self::types($budget->getDomainEvents()));
        self::assertTrue($budget->isOverBudget());
    }

    public function testSetBudgetKeepsSpent(): void
    {
        $period = new Period(2026, 5);
        $budget = Budget::define($period, Money::fromString('100'));
        $budget->recordSpending(Money::fromString('40'));
        $budget->clearDomainEvents();

        $budget->setBudget($period, Money::fromString('300'));

        self::assertSame([BudgetDefined::class], self::types($budget->getDomainEvents()));
        self::assertSame('40.0000', $budget->amountSpent()->amount());
        self::assertSame('300.0000', $budget->limitAmount()->amount());
        self::assertFalse($budget->isOverBudget());
    }

    // T09: raising the limit above spent is a fact of its own, recorded right after BudgetDefined
    public function testRaisingTheLimitAboveSpentEmitsNoLongerExceeded(): void
    {
        $period = new Period(2026, 5);
        $budget = Budget::define($period, Money::fromString('100'));
        $budget->recordSpending(Money::fromString('150'));
        $budget->clearDomainEvents();

        $budget->setBudget($period, Money::fromString('200'));

        $events = $budget->getDomainEvents();
        self::assertSame([BudgetDefined::class, BudgetNoLongerExceeded::class], self::types($events));
        self::assertSame($budget->budgetId(), $events[1]->budgetId());
        self::assertTrue($events[1]->period()->equals($period));
        self::assertSame('150.0000', $budget->amountSpent()->amount());
        self::assertFalse($budget->isOverBudget());
    }

    // Spent == limit is not over budget, so it also ends an overspend
    public function testRaisingTheLimitExactlyToSpentEmitsNoLongerExceeded(): void
    {
        $period = new Period(2026, 5);
        $budget = Budget::define($period, Money::fromString('100'));
        $budget->recordSpending(Money::fromString('150'));
        $budget->clearDomainEvents();

        $budget->setBudget($period, Money::fromString('150'));

        self::assertSame([BudgetDefined::class, BudgetNoLongerExceeded::class], self::types($budget->getDomainEvents()));
        self::assertFalse($budget->isOverBudget());
    }

    // T09: lowering the limit below spent is a crossing too, so BudgetExceeded is raised with the new amountOver
    public function testLoweringTheLimitBelowSpentEmitsExceeded(): void
    {
        $period = new Period(2026, 5);
        $budget = Budget::define($period, Money::fromString('100'));
        $budget->recordSpending(Money::fromString('80'));
        $budget->clearDomainEvents();

        $budget->setBudget($period, Money::fromString('50'));

        $events = $budget->getDomainEvents();
        self::assertSame([BudgetDefined::class, BudgetExceeded::class], self::types($events));
        self::assertSame('30.0000', $events[1]->amountOver()->amount());
        self::assertTrue($budget->isOverBudget());
    }

    // Regression: spent == new limit while NOT over budget must not raise BudgetNoLongerExceeded
    public function testLimitEqualToSpentWithoutOverspendEmitsOnlyDefined(): void
    {
        $period = new Period(2026, 5);
        $budget = Budget::define($period, Money::fromString('100'));
        $budget->recordSpending(Money::fromString('60'));
        $budget->clearDomainEvents();

        $budget->setBudget($period, Money::fromString('60'));

        self::assertSame([BudgetDefined::class], self::types($budget->getDomainEvents()));
        self::assertFalse($budget->isOverBudget());
    }

    public function testZeroLimitWithNothingSpentEmitsOnlyDefined(): void
    {
        $period = new Period(2026, 5);
        $budget = Budget::define($period, Money::fromString('100'));
        $budget->clearDomainEvents();

        $budget->setBudget($period, Money::zero());

        self::assertSame([BudgetDefined::class], self::types($budget->getDomainEvents()));
        self::assertFalse($budget->isOverBudget());
    }

    // The state does not flip, so there is nothing new to record
    public function testRedefinitionThatStaysOverBudgetEmitsOnlyDefined(): void
    {
        $period = new Period(2026, 5);
        $budget = Budget::define($period, Money::fromString('100'));
        $budget->recordSpending(Money::fromString('150'));
        $budget->clearDomainEvents();

        $budget->setBudget($period, Money::fromString('120'));
        $budget->setBudget($period, Money::fromString('10'));

        self::assertSame([BudgetDefined::class, BudgetDefined::class], self::types($budget->getDomainEvents()));
        self::assertTrue($budget->isOverBudget());
    }

    public function testNewCrossingAfterNoLongerExceededRaisesExceededAgain(): void
    {
        $period = new Period(2026, 5);
        $budget = Budget::define($period, Money::fromString('100'));
        $budget->recordSpending(Money::fromString('150'));
        $budget->setBudget($period, Money::fromString('200'));
        $budget->clearDomainEvents();

        $budget->recordSpending(Money::fromString('60'));

        $events = $budget->getDomainEvents();
        self::assertSame([BudgetConsumptionRecorded::class, BudgetExceeded::class], self::types($events));
        self::assertSame('10.0000', $events[1]->amountOver()->amount());
        self::assertTrue($budget->isOverBudget());
    }

    public function testSetBudgetRejectsAnotherPeriod(): void
    {
        $budget = Budget::define(new Period(2026, 5), Money::fromString('100'));

        $this->expectException(\DomainException::class);
        $budget->setBudget(new Period(2026, 6), Money::fromString('100'));
    }

    public function testNonPositiveSpendingIsRejected(): void
    {
        $budget = Budget::define(new Period(2026, 5), Money::fromString('100'));

        $this->expectException(\DomainException::class);
        $budget->recordSpending(Money::zero());
    }

    public function testExactDecimalsDoNotRaiseAFalseExceeded(): void
    {
        $budget = Budget::define(new Period(2026, 5), Money::fromString('0.3'));
        $budget->recordSpending(Money::fromString('0.1'));
        $budget->recordSpending(Money::fromString('0.2'));

        self::assertFalse($budget->isOverBudget());
    }

    /**
     * @param list<DomainEvent> $events
     * @return list<class-string>
     */
    private static function types(array $events): array
    {
        return array_map(static fn (DomainEvent $e): string => $e::class, $events);
    }
}
