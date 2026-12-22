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
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use PHPUnit\Framework\TestCase;

/**
 * Pure unit tests of the CategoryBudget Aggregate invariants (T01: overspend is allowed and flagged;
 * T09: a redefinition that flips the over-budget state records CategoryBudgetExceeded / CategoryBudgetNoLongerExceeded).
 */
final class CategoryBudgetAggregateTest extends TestCase
{
    private Period $period;
    private CategoryId $categoryId;

    protected function setUp(): void
    {
        $this->period = new Period(2026, 5);
        $this->categoryId = CategoryId::generate();
    }

    public function testDefineEmitsBudgetDefined(): void
    {
        $budget = $this->define('100');

        $events = $budget->getDomainEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(CategoryBudgetDefined::class, $events[0]);
        self::assertSame('100.0000', $events[0]->limitAmount()->amount());
        self::assertTrue($events[0]->categoryId()->equals($this->categoryId));
        self::assertTrue($events[0]->period()->equals($this->period));
        self::assertTrue($budget->categoryId()->equals($this->categoryId));
        self::assertSame('0.0000', $budget->amountSpent()->amount());
        self::assertFalse($budget->isOverBudget());
        self::assertSame(0, $budget->version());
    }

    public function testNegativeLimitIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->define('-1');
    }

    public function testSpendingWithinLimitDoesNotExceed(): void
    {
        $budget = $this->define('100');
        $budget->clearDomainEvents();

        $budget->recordSpending(Money::fromString('100'));

        self::assertSame([CategoryBudgetConsumptionRecorded::class], self::types($budget->getDomainEvents()));
        self::assertFalse($budget->isOverBudget());
    }

    public function testConsumptionCarriesTheNewSpentTotal(): void
    {
        $budget = $this->define('100');
        $budget->recordSpending(Money::fromString('30'));
        $budget->clearDomainEvents();

        $budget->recordSpending(Money::fromString('25.5'));

        $event = $budget->getDomainEvents()[0];
        self::assertInstanceOf(CategoryBudgetConsumptionRecorded::class, $event);
        self::assertSame('25.5000', $event->amount()->amount());
        self::assertSame('55.5000', $event->newSpent()->amount());
    }

    public function testCrossingTheLimitAllowsTheSpendAndRaisesExceededAfterConsumption(): void
    {
        $budget = $this->define('100');
        $budget->recordSpending(Money::fromString('80'));
        $budget->clearDomainEvents();

        $budget->recordSpending(Money::fromString('30.50'));

        $events = $budget->getDomainEvents();
        self::assertSame([CategoryBudgetConsumptionRecorded::class, CategoryBudgetExceeded::class], self::types($events));
        self::assertSame('10.5000', $events[1]->amountOver()->amount());
        self::assertSame('110.5000', $budget->amountSpent()->amount());
        self::assertTrue($budget->isOverBudget());
    }

    public function testExceededFiresOncePerCrossing(): void
    {
        $budget = $this->define('100');
        $budget->recordSpending(Money::fromString('150'));
        $budget->clearDomainEvents();

        $budget->recordSpending(Money::fromString('10'));

        self::assertSame([CategoryBudgetConsumptionRecorded::class], self::types($budget->getDomainEvents()));
        self::assertTrue($budget->isOverBudget());
    }

    public function testSetBudgetKeepsSpent(): void
    {
        $budget = $this->define('100');
        $budget->recordSpending(Money::fromString('40'));
        $budget->clearDomainEvents();

        $budget->setBudget($this->period, $this->categoryId, Money::fromString('300'));

        self::assertSame([CategoryBudgetDefined::class], self::types($budget->getDomainEvents()));
        self::assertSame('40.0000', $budget->amountSpent()->amount());
        self::assertSame('300.0000', $budget->limitAmount()->amount());
        self::assertFalse($budget->isOverBudget());
    }

    // T09: raising the limit above spent is a fact of its own, recorded right after CategoryBudgetDefined
    public function testRaisingTheLimitAboveSpentEmitsNoLongerExceeded(): void
    {
        $budget = $this->define('100');
        $budget->recordSpending(Money::fromString('150'));
        $budget->clearDomainEvents();

        $budget->setBudget($this->period, $this->categoryId, Money::fromString('200'));

        $events = $budget->getDomainEvents();
        self::assertSame([CategoryBudgetDefined::class, CategoryBudgetNoLongerExceeded::class], self::types($events));
        self::assertTrue($events[1]->categoryId()->equals($this->categoryId));
        self::assertTrue($events[1]->period()->equals($this->period));
        self::assertSame('150.0000', $budget->amountSpent()->amount());
        self::assertFalse($budget->isOverBudget());
    }

    // Spent == limit is not over budget, so it also ends an overspend
    public function testRaisingTheLimitExactlyToSpentEmitsNoLongerExceeded(): void
    {
        $budget = $this->define('100');
        $budget->recordSpending(Money::fromString('150'));
        $budget->clearDomainEvents();

        $budget->setBudget($this->period, $this->categoryId, Money::fromString('150'));

        self::assertSame([CategoryBudgetDefined::class, CategoryBudgetNoLongerExceeded::class], self::types($budget->getDomainEvents()));
        self::assertFalse($budget->isOverBudget());
    }

    // T09: lowering the limit below spent is a crossing too, so CategoryBudgetExceeded is raised with the new amountOver
    public function testLoweringTheLimitBelowSpentEmitsExceeded(): void
    {
        $budget = $this->define('100');
        $budget->recordSpending(Money::fromString('80'));
        $budget->clearDomainEvents();

        $budget->setBudget($this->period, $this->categoryId, Money::fromString('50'));

        $events = $budget->getDomainEvents();
        self::assertSame([CategoryBudgetDefined::class, CategoryBudgetExceeded::class], self::types($events));
        self::assertSame('30.0000', $events[1]->amountOver()->amount());
        self::assertTrue($budget->isOverBudget());
    }

    // Regression: spent == new limit while NOT over budget must not raise CategoryBudgetNoLongerExceeded
    public function testLimitEqualToSpentWithoutOverspendEmitsOnlyDefined(): void
    {
        $budget = $this->define('100');
        $budget->recordSpending(Money::fromString('60'));
        $budget->clearDomainEvents();

        $budget->setBudget($this->period, $this->categoryId, Money::fromString('60'));

        self::assertSame([CategoryBudgetDefined::class], self::types($budget->getDomainEvents()));
        self::assertFalse($budget->isOverBudget());
    }

    public function testZeroLimitWithNothingSpentEmitsOnlyDefined(): void
    {
        $budget = $this->define('100');
        $budget->clearDomainEvents();

        $budget->setBudget($this->period, $this->categoryId, Money::zero());

        self::assertSame([CategoryBudgetDefined::class], self::types($budget->getDomainEvents()));
        self::assertFalse($budget->isOverBudget());
    }

    // The state does not flip, so there is nothing new to record
    public function testRedefinitionThatStaysOverBudgetEmitsOnlyDefined(): void
    {
        $budget = $this->define('100');
        $budget->recordSpending(Money::fromString('150'));
        $budget->clearDomainEvents();

        $budget->setBudget($this->period, $this->categoryId, Money::fromString('120'));
        $budget->setBudget($this->period, $this->categoryId, Money::fromString('10'));

        self::assertSame([CategoryBudgetDefined::class, CategoryBudgetDefined::class], self::types($budget->getDomainEvents()));
        self::assertTrue($budget->isOverBudget());
    }

    public function testNewCrossingAfterNoLongerExceededRaisesExceededAgain(): void
    {
        $budget = $this->define('100');
        $budget->recordSpending(Money::fromString('150'));
        $budget->setBudget($this->period, $this->categoryId, Money::fromString('200'));
        $budget->clearDomainEvents();

        $budget->recordSpending(Money::fromString('60'));

        $events = $budget->getDomainEvents();
        self::assertSame([CategoryBudgetConsumptionRecorded::class, CategoryBudgetExceeded::class], self::types($events));
        self::assertSame('10.0000', $events[1]->amountOver()->amount());
        self::assertTrue($budget->isOverBudget());
    }

    public function testSetBudgetRejectsAnotherPeriod(): void
    {
        $budget = $this->define('100');

        $this->expectException(\DomainException::class);
        $budget->setBudget(new Period(2026, 6), $this->categoryId, Money::fromString('100'));
    }

    public function testSetBudgetRejectsAnotherCategory(): void
    {
        $budget = $this->define('100');

        $this->expectException(\DomainException::class);
        $budget->setBudget($this->period, CategoryId::generate(), Money::fromString('100'));
    }

    public function testNonPositiveSpendingIsRejected(): void
    {
        $budget = $this->define('100');

        $this->expectException(\DomainException::class);
        $budget->recordSpending(Money::zero());
    }

    public function testExactDecimalsDoNotRaiseAFalseExceeded(): void
    {
        $budget = $this->define('0.3');
        $budget->recordSpending(Money::fromString('0.1'));
        $budget->recordSpending(Money::fromString('0.2'));

        self::assertFalse($budget->isOverBudget());
    }

    // Each (category, period) is its own aggregate: spending in one never touches another
    public function testSpendingInOneCategoryDoesNotTouchAnother(): void
    {
        $groceries = $this->define('100');
        $rent = CategoryBudget::define($this->period, CategoryId::generate(), Money::fromString('100'));

        $groceries->recordSpending(Money::fromString('150'));

        self::assertSame('0.0000', $rent->amountSpent()->amount());
        self::assertFalse($rent->isOverBudget());
        self::assertSame([CategoryBudgetDefined::class], self::types($rent->getDomainEvents()));
    }

    private function define(string $limit): CategoryBudget
    {
        return CategoryBudget::define($this->period, $this->categoryId, Money::fromString($limit));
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
