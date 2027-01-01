<?php

declare(strict_types=1);

namespace App\Accounts\Domain\Events;

use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use DateTimeImmutable;

class MoneyWithdrawn implements DomainEvent
{
    public function __construct(
        private AccountId $accountId,
        private ?UserId $ownerId,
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

    // The acting user; null for events recorded before the acting user was tracked
    public function ownerId(): ?UserId
    {
        return $this->ownerId;
    }

    public function money(): Money
    {
        return $this->amount;
    }
}
