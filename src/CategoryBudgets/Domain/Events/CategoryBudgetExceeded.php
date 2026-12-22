<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Domain\Events;

use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use DateTimeImmutable;

/**
 * Spending crossed the limit. amountOver = amountSpent - limitAmount at the moment of crossing.
 * Raised once per crossing; the spend itself is recorded by the preceding CategoryBudgetConsumptionRecorded.
 */
final readonly class CategoryBudgetExceeded implements DomainEvent
{
    public function __construct(
        private Period $period,
        private CategoryId $categoryId,
        private Money $amountOver,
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

    public function amountOver(): Money
    {
        return $this->amountOver;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
