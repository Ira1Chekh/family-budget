<?php

declare(strict_types=1);

namespace App\Budgets\Domain\Events;

use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\Money;
use DateTimeImmutable;

/**
 * The budget limit for a period was set or redefined. Amount already spent is not affected.
 */
final readonly class BudgetDefined implements DomainEvent
{
    public function __construct(
        private BudgetId $budgetId,
        private Period $period,
        private Money $limitAmount,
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

    public function limitAmount(): Money
    {
        return $this->limitAmount;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
