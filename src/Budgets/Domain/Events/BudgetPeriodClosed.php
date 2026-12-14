<?php

declare(strict_types=1);

namespace App\Budgets\Domain\Events;

use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\Money;
use DateTimeImmutable;

final readonly class BudgetPeriodClosed implements DomainEvent
{
    public function __construct(
        private BudgetId $budgetId,
        private Period $period,
        private Money $remainingAmount,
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

    public function remainingAmount(): Money
    {
        return $this->remainingAmount;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
