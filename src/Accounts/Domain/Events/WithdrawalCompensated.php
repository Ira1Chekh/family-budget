<?php

namespace App\Accounts\Domain\Events;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\Money;
use DateTimeImmutable;

class WithdrawalCompensated implements DomainEvent
{
    public function __construct(
        private AccountId $accountId,
        private Money $amount,
        private DateTimeImmutable $occurredAt,
    ) {
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function accountId(): AccountId
    {
        return $this->accountId;
    }

    public function money(): Money
    {
        return $this->amount;
    }
}
