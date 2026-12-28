<?php

namespace App\CategoryBudgets\Domain\Events;

use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use DateTimeImmutable;

final readonly class CarryOverApplied implements DomainEvent
{
    public function __construct(
        private Period $period,
        private Period $fromPeriod,
        private CategoryId $categoryId,
        private Money $amount,
        private DateTimeImmutable $occurredAt,
    ) {
    }

    public function period(): Period
    {
        return $this->period;
    }

    public function fromPeriod(): Period
    {
        return $this->fromPeriod;
    }

    public function categoryId(): CategoryId
    {
        return $this->categoryId;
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
