<?php

namespace App\Transactions\Domain\Events;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\Money;
use App\Transactions\Domain\ValueObjects\TransactionId;
use DateTimeImmutable;

final readonly class TransactionRecorded implements DomainEvent
{
    public function __construct(
        private TransactionId $transactionId,
        private AccountId $accountId,
        private Money $amount,
        private ?string $reference,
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

    public function amount(): Money
    {
        return $this->amount;
    }

    public function reference(): ?string
    {
        return $this->reference;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
