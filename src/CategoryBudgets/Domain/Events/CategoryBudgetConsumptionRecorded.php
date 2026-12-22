<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Domain\Events;

use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use DateTimeImmutable;

/**
 * Money was spent against the budget.
 */
final readonly class CategoryBudgetConsumptionRecorded implements DomainEvent
{
    public function __construct(
        private Period $period,
        private CategoryId $categoryId,
        private Money $amount,
        private Money $newSpent,
        private DateTimeImmutable $occurredAt,
    ) {
    }

    public function period(): Period
    {
        return $this->period;
    }

    public function categoryId(): CategoryId
    {
        return $this->categoryId;
    }

    public function amount(): Money
    {
        return $this->amount;
    }

    public function newSpent(): Money
    {
        return $this->newSpent;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
