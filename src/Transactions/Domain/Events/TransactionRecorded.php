<?php

namespace App\Transactions\Domain\Events;

use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Transactions\Domain\ValueObjects\TransactionId;
use DateTimeImmutable;

final readonly class TransactionRecorded implements DomainEvent
{
    public function __construct(
        private TransactionId $transactionId,
        private AccountId $accountId,
        private CategoryId $categoryId,
        private Money $amount,
        private ?string $description,
        private DateTimeImmutable $occurredAt,
    ) {
    }

    public function transactionId(): TransactionId
    {
        return $this->transactionId;
    }

    public function accountId(): AccountId
    {
        return $this->accountId;
    }

    public function categoryId(): CategoryId
    {
        return $this->categoryId;
    }

    public function amount(): Money
    {
        return $this->amount;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
