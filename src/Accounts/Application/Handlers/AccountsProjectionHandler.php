<?php

declare(strict_types=1);

namespace App\Accounts\Application\Handlers;

use App\Accounts\Application\Port\Out\AccountProjectionStore;
use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\AccountShared;
use App\Accounts\Domain\Events\MoneyDeposited;
use App\Accounts\Domain\Events\MoneyWithdrawn;
use App\Accounts\Domain\Events\RefundCredited;
use App\Accounts\Domain\Events\WithdrawalCompensated;
use App\Shared\Domain\Event\StoredEvent;

final class AccountsProjectionHandler
{
    public function __construct(
        private AccountProjectionStore $projectionStore,
    ) {
    }

    // Takes StoredEvent, not DomainEvent: the sequence number is what makes the projection idempotent and ordered
    public function handle(StoredEvent $storedEvent): void
    {
        $event = $storedEvent->event();
        $sequenceNumber = $storedEvent->sequenceNumber();

        match (true) {
            $event instanceof AccountOpened => $this->projectionStore->insertNewRow(
                accountId: $event->accountId(),
                ownerId: $event->ownerId(),
                initialBalance: $event->initialAmount(),
                occurredAt: $event->occurredAt(),
                sequenceNumber: $sequenceNumber,
            ),
            $event instanceof MoneyDeposited => $this->projectionStore->applyIfNewer(
                accountId: $event->accountId(),
                delta: $event->money(),
                sequenceNumber: $sequenceNumber,
            ),
            $event instanceof MoneyWithdrawn => $this->projectionStore->applyIfNewer(
                accountId: $event->accountId(),
                delta: $event->money()->negate(),
                sequenceNumber: $sequenceNumber,
            ),
            $event instanceof WithdrawalCompensated, $event instanceof RefundCredited
            => $this->projectionStore->applyIfNewer(
                accountId: $event->accountId(),
                delta: $event->money(),
                sequenceNumber: $sequenceNumber,
            ),
            $event instanceof AccountShared => $this->projectionStore->addOwner(
              accountId: $event->accountId(),
              newOwnerId: $event->newOwnerId(),
              sequenceNumber: $sequenceNumber,
            ),
            default => throw new \LogicException(sprintf('Accounts projection cannot apply unknown event %s', $event::class)),
        };
    }
}
