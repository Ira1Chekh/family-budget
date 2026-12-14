<?php

declare(strict_types=1);

namespace App\Budgets\Domain\Entities;

use App\Budgets\Domain\Events\BudgetConsumptionRecorded;
use App\Budgets\Domain\Events\BudgetDefined;
use App\Budgets\Domain\Events\BudgetExceeded;
use App\Budgets\Domain\Events\BudgetNoLongerExceeded;
use App\Budgets\Domain\Events\BudgetPeriodClosed;
use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Aggregate\AggregateRoot;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\Money;
use DateTimeImmutable;

/**
 * Budget Aggregate Root: how much a family intends to spend in one period.
 *
 * Design choice: allow + flag.
 * Spending past the limit is NOT rejected. recordSpending() always records the spend
 * (BudgetConsumptionRecorded) and, when the total first crosses the limit, also raises
 * BudgetExceeded and sets overBudget = true. The overspend is a fact the domain wants to keep
 * in history (auditable, visible to projections, replayable), not an error to throw away.
 * Alternative: reject the spend with a domain error. That keeps the invariant hard, but the money
 * has already left the account in the real world, so once transactions are wired in (Lab 5)
 * a rejected budget would need compensation logic. A budget is an intent, not a balance, so we allow.
 *
 * Encapsulation: there are no setters and every field is private. State changes only inside
 * apply(event), both for live commands and for rehydrate(); the state is exposed read-only.
 */
final class Budget extends AggregateRoot
{
    private BudgetId $budgetId;
    private Period $period;
    private Money $limitAmount;
    private Money $amountSpent;
    private bool $overBudget = false;
    private int $version = 0;

    private function __construct()
    {
        $this->amountSpent = Money::zero();
    }

    // Creates a new budget for a period
    public static function define(Period $period, Money $limitAmount): self
    {
        self::assertValidLimit($limitAmount);

        $budget = new self();
        $budget->record(new BudgetDefined(
            budgetId: BudgetId::generate(),
            period: $period,
            limitAmount: $limitAmount,
            occurredAt: new DateTimeImmutable(),
        ));

        return $budget;
    }

    // Redefines the limit; amountSpent is kept. If the new limit flips the over-budget state, the decision
    // is recorded as an event (BudgetExceeded / BudgetNoLongerExceeded), so projections never recompute it.
    public function setBudget(Period $period, Money $limitAmount): void
    {
        self::assertValidLimit($limitAmount);
        if (!$period->equals($this->period)) {
            throw new \DomainException(sprintf(
                'Budget %s belongs to period %s and cannot be moved to %s',
                $this->budgetId->toString(),
                $this->period->toString(),
                $period->toString(),
            ));
        }

        $occurredAt = new DateTimeImmutable();

        $this->record(new BudgetDefined(
            budgetId: $this->budgetId,
            period: $this->period,
            limitAmount: $limitAmount,
            occurredAt: $occurredAt,
        ));

        if (!$this->overBudget && $this->amountSpent->isGreaterThan($this->limitAmount)) {
            $this->record(new BudgetExceeded(
                budgetId: $this->budgetId,
                period: $this->period,
                amountOver: $this->amountSpent->subtract($this->limitAmount),
                occurredAt: $occurredAt,
            ));
        }
        if ($this->overBudget
            && ($this->amountSpent->isLessThan($this->limitAmount)
            || $this->amountSpent->equals($this->limitAmount))) {
            $this->record(new BudgetNoLongerExceeded(
                budgetId: $this->budgetId,
                period: $this->period,
                occurredAt: $occurredAt,
            ));
        }
    }

    public function recordSpending(Money $amount): void
    {
        if (!$amount->isPositive()) {
            throw new \DomainException('Spending amount must be positive');
        }

        $occurredAt = new DateTimeImmutable();

        $this->record(new BudgetConsumptionRecorded(
            budgetId: $this->budgetId,
            period: $this->period,
            amount: $amount,
            occurredAt: $occurredAt,
        ));

        // Once per crossing: while already over budget, further spending raises no new BudgetExceeded
        if (!$this->overBudget && $this->amountSpent->isGreaterThan($this->limitAmount)) {
            $this->record(new BudgetExceeded(
                budgetId: $this->budgetId,
                period: $this->period,
                amountOver: $this->amountSpent->subtract($this->limitAmount),
                occurredAt: $occurredAt,
            ));
        }
    }

    // Period transitions (stretch T10) are not implemented yet: closing a period deliberately does nothing.
    // BudgetPeriodClosed is not supported by the event store, so it must not be recorded until then.
    public function closePeriod(): void
    {
    }

    public static function startNewPeriod(Period $newPeriod, Money $baseLimit, Money $carryOver): Budget
    {
        return self::define(
            period: $newPeriod,
            limitAmount: $baseLimit->add($carryOver),
        );
    }

    /**
     * @param list<StoredEvent> $storedEvents
     */
    public static function rehydrate(array $storedEvents): self
    {
        if ([] === $storedEvents) {
            throw new \InvalidArgumentException('Cannot rehydrate a Budget without events');
        }

        $budget = new self();

        foreach ($storedEvents as $storedEvent) {
            $budget->apply($storedEvent->event());
            $budget->version = $storedEvent->sequenceNumber();
        }

        return $budget;
    }

    public function budgetId(): BudgetId
    {
        return $this->budgetId;
    }

    public function period(): Period
    {
        return $this->period;
    }

    public function limitAmount(): Money
    {
        return $this->limitAmount;
    }

    public function amountSpent(): Money
    {
        return $this->amountSpent;
    }

    public function isOverBudget(): bool
    {
        return $this->overBudget;
    }

    // Sequence number of the last stored event this Budget was loaded from (0 for a new, unsaved budget)
    public function version(): int
    {
        return $this->version;
    }

    private static function assertValidLimit(Money $limitAmount): void
    {
        if ($limitAmount->isNegative()) {
            throw new \DomainException('Limit amount must not be negative');
        }
    }

    private function record(DomainEvent $event): void
    {
        $this->apply($event);
        $this->registerEvent($event);
    }

    private function apply(DomainEvent $event): void
    {
        match (true) {
            $event instanceof BudgetDefined => $this->applyBudgetDefined($event),
            $event instanceof BudgetConsumptionRecorded => $this->applyBudgetConsumptionRecorded($event),
            $event instanceof BudgetExceeded => $this->applyBudgetExceeded(),
            $event instanceof BudgetNoLongerExceeded => $this->applyBudgetNoLongerExceeded(),
            $event instanceof BudgetPeriodClosed => null,
            default => throw new \LogicException(sprintf('Budget cannot apply unknown event %s', $event::class)),
        };
    }

    // amountSpent and overBudget are untouched: the flag changes only via BudgetExceeded / BudgetNoLongerExceeded
    private function applyBudgetDefined(BudgetDefined $event): void
    {
        $this->budgetId = $event->budgetId();
        $this->period = $event->period();
        $this->limitAmount = $event->limitAmount();
    }

    // overBudget is not touched here: that is BudgetExceeded's job
    private function applyBudgetConsumptionRecorded(BudgetConsumptionRecorded $event): void
    {
        $this->amountSpent = $this->amountSpent->add($event->amount());
    }

    // amountSpent is not touched here: the spend was recorded by the preceding BudgetConsumptionRecorded
    private function applyBudgetExceeded(): void
    {
        $this->overBudget = true;
    }

    private function applyBudgetNoLongerExceeded(): void
    {
        $this->overBudget = false;
    }
}
