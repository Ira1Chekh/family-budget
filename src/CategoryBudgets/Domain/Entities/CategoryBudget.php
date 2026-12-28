<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Domain\Entities;

use App\CategoryBudgets\Domain\Events\BudgetPeriodClosed;
use App\CategoryBudgets\Domain\Events\BudgetRolledOver;
use App\CategoryBudgets\Domain\Events\CarryOverApplied;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Events\CategoryBudgetExceeded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetNoLongerExceeded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetRefunded;
use App\CategoryBudgets\Domain\Exceptions\RefundExceedsSpendingException;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Aggregate\AggregateRoot;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\TransactionId;
use DateTimeImmutable;

/**
 * CategoryBudget Aggregate Root: how much a family intends to spend on one category in one period.
 * Identity is the composite key (categoryId, period).
 *
 * Design choice: allow + flag.
 * Spending past the limit is NOT rejected. recordSpending() always records the spend
 * (CategoryBudgetConsumptionRecorded) and, when the total first crosses the limit, also raises
 * CategoryBudgetExceeded and sets overBudget = true. The overspend is a fact the domain wants to keep
 * in history (auditable, visible to projections, replayable), not an error to throw away.
 * Alternative: reject the spend with a domain error. That keeps the invariant hard, but the money
 * has already left the account in the real world, so once transactions are wired in (Lab 5)
 * a rejected budget would need compensation logic. A budget is an intent, not a balance, so we allow.
 *
 * Encapsulation: there are no setters and every field is private. State changes only inside
 * apply(event), both for live commands and for rehydrate(); the state is exposed read-only.
 */
final class CategoryBudget extends AggregateRoot
{
    private Period $period;
    private CategoryId $categoryId;
    private Money $limitAmount;
    private Money $amountSpent;
    private bool $overBudget = false;
    private bool $isClosed = false;
    private Money $carriedOver;
    private ?Period $receivedFrom = null;
    private int $version = 0;

    private function __construct()
    {
        $this->amountSpent = Money::zero();
        $this->carriedOver = Money::zero();
    }

    // Creates a new budget for a period
    public static function define(Period $period, CategoryId $categoryId, Money $limitAmount): self
    {
        self::assertValidLimit($limitAmount);

        $budget = new self();
        $budget->record(new CategoryBudgetDefined(
            period: $period,
            categoryId: $categoryId,
            limitAmount: $limitAmount,
            occurredAt: new DateTimeImmutable(),
        ));

        return $budget;
    }

    // Redefines the limit; amountSpent is kept. If the new limit flips the over-budget state, the decision
    // is recorded as an event (CategoryBudgetExceeded / CategoryBudgetNoLongerExceeded), so projections never recompute it.
    public function setBudget(Period $period, CategoryId $categoryId, Money $limitAmount): void
    {
        self::assertValidLimit($limitAmount);
        if (!$period->equals($this->period)) {
            throw new \DomainException(sprintf(
                'CategoryBudget belongs to period %s and cannot be moved to %s',
                $this->period->toString(),
                $period->toString(),
            ));
        }
        if (!$categoryId->equals($this->categoryId)) {
            throw new \DomainException('CategoryBudget does not belong to this category');
        }

        $occurredAt = new DateTimeImmutable();

        $this->record(new CategoryBudgetDefined(
            period: $this->period,
            categoryId: $this->categoryId,
            limitAmount: $limitAmount,
            occurredAt: $occurredAt,
        ));

        if (!$this->overBudget && $this->amountSpent->isGreaterThan($this->effectiveLimit())) {
            $this->record(new CategoryBudgetExceeded(
                period: $this->period,
                categoryId: $this->categoryId,
                amountOver: $this->amountSpent->subtract($this->effectiveLimit()),
                occurredAt: $occurredAt,
            ));
        }
        if ($this->overBudget
            && ($this->amountSpent->isLessThan($this->effectiveLimit())
            || $this->amountSpent->equals($this->effectiveLimit()))) {
            $this->record(new CategoryBudgetNoLongerExceeded(
                period: $this->period,
                categoryId: $this->categoryId,
                occurredAt: $occurredAt,
            ));
        }
    }

    public function recordSpending(Money $amount, ?DateTimeImmutable $occurredAt = null): void
    {
        if (!$amount->isPositive()) {
            throw new \DomainException('Spending amount must be positive');
        }

        $occurredAt ??= new DateTimeImmutable();

        $this->record(new CategoryBudgetConsumptionRecorded(
            period: $this->period,
            categoryId: $this->categoryId,
            amount: $amount,
            newSpent: $this->amountSpent->add($amount),
            occurredAt: $occurredAt,
        ));

        // Once per crossing: while already over budget, further spending raises no new CategoryBudgetExceeded
        if (!$this->overBudget && $this->amountSpent->isGreaterThan($this->effectiveLimit())) {
            $this->record(new CategoryBudgetExceeded(
                period: $this->period,
                categoryId: $this->categoryId,
                amountOver: $this->amountSpent->subtract($this->effectiveLimit()),
                occurredAt: $occurredAt,
            ));
        }
    }

    public function close(\DateTimeImmutable $occurredAt): void
    {
        $event = new BudgetPeriodClosed(
            period: $this->period,
            categoryId: $this->categoryId,
            occurredAt: $occurredAt
        );
        $this->record($event);
    }

    public function leftover(): Money
    {
        return $this->effectiveLimit()->subtract($this->amountSpent);
    }

    public function effectiveLimit(): Money
    {
        return $this->limitAmount->add($this->carriedOver);
    }

    public function applyCarryOver(Period $fromPeriod, Money $amount, DateTimeImmutable $occurredAt): void
    {
        if ($this->receivedFrom?->equals($fromPeriod)) {
            return;
        }

        $event = new CarryOverApplied(
            period: $this->period(),
            fromPeriod: $fromPeriod,
            categoryId: $this->categoryId,
            amount: $amount,
            occurredAt: $occurredAt,
        );
        $this->record($event);

        if ($this->overBudget && !$this->amountSpent->isGreaterThan($this->effectiveLimit())) {
            $this->record(new CategoryBudgetNoLongerExceeded(
                period: $this->period,
                categoryId: $this->categoryId,
                occurredAt: $occurredAt,
            ));
        }
    }

    public function rollOver(Period $toPeriod, DateTimeImmutable $occurredAt): void
    {
        $leftover = $this->leftover();
        if (!$leftover->isPositive()) {
            return;
        }

        $this->record(new BudgetRolledOver(
            period: $this->period,
            categoryId: $this->categoryId,
            toPeriod: $toPeriod,
            amount: $leftover,
            occurredAt: $occurredAt,
        ));
    }

    public function assertCanRefund(Money $amount): void
    {
        if ($amount->isGreaterThan($this->amountSpent)) {
            throw new RefundExceedsSpendingException();
        }
    }

    public function refund(TransactionId $transactionId, Money $amount, \DateTimeImmutable $occurredAt): void
    {
        $this->assertCanRefund($amount);
        $this->recordRefunded($transactionId, $amount, $occurredAt);
    }

    public function applyLateRefund(TransactionId $transactionId, Money $amount, DateTimeImmutable $occurredAt): void
    {
        $reduction = $amount->isGreaterThan($this->amountSpent) ? $this->amountSpent : $amount;
        if ($reduction->isPositive()) {
            $this->recordRefunded($transactionId, $reduction, $occurredAt);
        }
    }

    private function recordRefunded(TransactionId $transactionId, Money $amount, \DateTimeImmutable $occurredAt): void
    {
        $this->record(new CategoryBudgetRefunded(
            period: $this->period,
            categoryId: $this->categoryId,
            transactionId: $transactionId,
            amount: $amount,
            occurredAt: $occurredAt,
        ));

        if ($this->overBudget && !$this->amountSpent->isGreaterThan($this->effectiveLimit())) {
            $this->record(new CategoryBudgetNoLongerExceeded(
                period: $this->period,
                categoryId: $this->categoryId,
                occurredAt: $occurredAt,
            ));
        }
    }

    /**
     * @param list<StoredEvent> $storedEvents
     */
    public static function rehydrate(array $storedEvents): self
    {
        if ([] === $storedEvents) {
            throw new \InvalidArgumentException('Cannot rehydrate a CategoryBudget without events');
        }

        $budget = new self();

        foreach ($storedEvents as $storedEvent) {
            $budget->apply($storedEvent->event());
            $budget->version = $storedEvent->sequenceNumber();
        }

        return $budget;
    }

    public function period(): Period
    {
        return $this->period;
    }

    public function categoryId(): CategoryId
    {
        return $this->categoryId;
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

    public function isClosed(): bool
    {
        return $this->isClosed;
    }

    // Sequence number of the last stored event this CategoryBudget was loaded from (0 for a new, unsaved budget)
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
            $event instanceof CategoryBudgetDefined => $this->applyBudgetDefined($event),
            $event instanceof CategoryBudgetConsumptionRecorded => $this->applyBudgetConsumptionRecorded($event),
            $event instanceof CategoryBudgetExceeded => $this->applyBudgetExceeded(),
            $event instanceof CategoryBudgetNoLongerExceeded => $this->applyBudgetNoLongerExceeded(),
            $event instanceof BudgetPeriodClosed => $this->isClosed = true,
            $event instanceof CarryOverApplied => $this->applyCarriedOver($event),
            $event instanceof BudgetRolledOver => null,
            $event instanceof CategoryBudgetRefunded => $this->amountSpent = $this->amountSpent->subtract($event->amount()),
            default => throw new \LogicException(sprintf('CategoryBudget cannot apply unknown event %s', $event::class)),
        };
    }

    // amountSpent and overBudget are untouched: the flag changes only via CategoryBudgetExceeded / CategoryBudgetNoLongerExceeded
    private function applyBudgetDefined(CategoryBudgetDefined $event): void
    {
        $this->period = $event->period();
        $this->categoryId = $event->categoryId();
        $this->limitAmount = $event->limitAmount();
    }

    // overBudget is not touched here: that is CategoryBudgetExceeded's job
    private function applyBudgetConsumptionRecorded(CategoryBudgetConsumptionRecorded $event): void
    {
        // newSpent is carried for consumers (projections, process managers); the aggregate keeps its own sum
        $this->amountSpent = $this->amountSpent->add($event->amount());
    }

    // amountSpent is not touched here: the spend was recorded by the preceding CategoryBudgetConsumptionRecorded
    private function applyBudgetExceeded(): void
    {
        $this->overBudget = true;
    }

    private function applyBudgetNoLongerExceeded(): void
    {
        $this->overBudget = false;
    }

    private function applyCarriedOver(CarryOverApplied $event):void
    {
        $this->carriedOver =  $this->carriedOver->add($event->amount());
        $this->receivedFrom = $event->fromPeriod();
    }
}
