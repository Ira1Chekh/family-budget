<?php

namespace App\CategoryBudgets\Application\Command;

use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\TransactionId;
use App\Shared\Domain\ValueObjects\UserId;

final readonly class RecordRefundCommand
{
    public function __construct(
        private TransactionId $transactionId,
        private UserId $ownerId,
        private Money $amount,
        // Taken from the injectable clock, never from the client; determines the budget period
        private \DateTimeImmutable $occurredAt,
    ){
        if (!$this->amount->isPositive()) {
            throw new \DomainException('Amount should be positive number');
        }
    }

    public function transactionId(): TransactionId
    {
        return $this->transactionId;
    }

    public function ownerId(): UserId
    {
        return $this->ownerId;
    }

    public function amount(): Money
    {
        return $this->amount;
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
