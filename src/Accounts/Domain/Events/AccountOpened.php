<?php

declare(strict_types=1);

namespace App\Accounts\Domain\Events;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use DateTimeImmutable;

class AccountOpened implements DomainEvent
{
    public function __construct(
        private AccountId $accountId,
        private UserId $ownerId,
        private Money $initialAmount,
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

    public function ownerId(): UserId
    {
        return $this->ownerId;
    }

    public function initialAmount(): Money
    {
        return $this->initialAmount;
    }
}
