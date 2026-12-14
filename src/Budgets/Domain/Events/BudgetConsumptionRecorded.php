<?php

declare(strict_types=1);

namespace App\Budgets\Domain\Events;

use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\Money;
use DateTimeImmutable;

/**
 * Money was spent against the budget.
 */
final readonly class BudgetConsumptionRecorded implements DomainEvent
{
    public function __construct(
        private BudgetId $budgetId,
        private Period $period,
        private Money $amount,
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

    public function amount(): Money
    {
        return $this->amount;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
