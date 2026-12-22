<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Domain\Events;

use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use DateTimeImmutable;

/**
 * The budget limit for a period was set or redefined. Amount already spent is not affected.
 */
final readonly class CategoryBudgetDefined implements DomainEvent
{
    public function __construct(
        private Period $period,
        private CategoryId $categoryId,
        private Money $limitAmount,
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

    public function limitAmount(): Money
    {
        return $this->limitAmount;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
