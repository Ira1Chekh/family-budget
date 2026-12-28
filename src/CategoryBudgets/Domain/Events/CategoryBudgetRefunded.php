<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Domain\Events;

use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\TransactionId;
use DateTimeImmutable;

final readonly class CategoryBudgetRefunded implements DomainEvent
{
    public function __construct(
        private Period $period,
        private CategoryId $categoryId,
        private TransactionId $transactionId,
        private Money $amount,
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

    public function transactionId(): TransactionId
    {
        return $this->transactionId;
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

