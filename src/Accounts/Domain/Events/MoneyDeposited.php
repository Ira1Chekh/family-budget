<?php

declare(strict_types=1);

namespace App\Accounts\Domain\Events;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use DateTimeImmutable;

class MoneyDeposited implements DomainEvent
{
    public function __construct(
        private AccountId $accountId,
        // Not needed to replay the aggregate, but stored so projections (read models per owner) need no lookup
        private UserId $ownerId,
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

    public function ownerId(): UserId
    {
        return $this->ownerId;
    }

    public function money(): Money
    {
        return $this->amount;
    }
}
