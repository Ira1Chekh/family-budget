<?php

declare(strict_types=1);

namespace App\Budgets\Domain\Events;

use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\Money;
use DateTimeImmutable;

/**
 * Spending crossed the limit. amountOver = amountSpent - limitAmount at the moment of crossing.
 * Raised once per crossing; the spend itself is recorded by the preceding BudgetConsumptionRecorded.
 */
final readonly class BudgetExceeded implements DomainEvent
{
    public function __construct(
        private BudgetId $budgetId,
        private Period $period,
        private Money $amountOver,
        private DateTimeImmutable $occurredAt,
    ) {
    }

    public function budgetId(): BudgetId
    {
        return $this->budgetId;
    }

    public function period(): Period
    {
        return $this->period;
    }

    public function amountOver(): Money
    {
        return $this->amountOver;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
