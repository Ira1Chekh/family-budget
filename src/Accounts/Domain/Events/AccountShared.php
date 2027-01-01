<?php

declare(strict_types=1);

namespace App\Accounts\Domain\Events;

use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\UserId;
use DateTimeImmutable;

class AccountShared implements DomainEvent
{
    public function __construct(
        private AccountId $accountId,
        private UserId $ownerId,
        private UserId $newOwnerId,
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

    // The acting user: the existing owner who shared the account
    public function ownerId(): UserId
    {
        return $this->ownerId;
    }

    // The co-owner added by this event
    public function newOwnerId(): UserId
    {
        return $this->newOwnerId;
    }
}
