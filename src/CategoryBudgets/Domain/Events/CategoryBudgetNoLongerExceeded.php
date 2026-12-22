<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Domain\Events;

use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use DateTimeImmutable;

final readonly class CategoryBudgetNoLongerExceeded implements DomainEvent
{
    public function __construct(
        private Period $period,
        private CategoryId $categoryId,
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

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
