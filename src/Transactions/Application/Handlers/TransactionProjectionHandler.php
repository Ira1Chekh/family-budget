<?php

namespace App\Transactions\Application\Handlers;

use App\Shared\Domain\Event\StoredEvent;
use App\Transactions\Application\Port\Out\TransactionProjectionStore;
use App\Transactions\Domain\Events\TransactionRecorded;

final class TransactionProjectionHandler
{
    public function __construct(
        private TransactionProjectionStore $transactionProjectionStore,
    ){}

    public function handle(StoredEvent $storedEvent): void
    {
        $event = $storedEvent->event();
        $sequenceNumber = $storedEvent->sequenceNumber();

        match (true) {
            $event instanceof TransactionRecorded => $this->transactionProjectionStore->insert(
                transactionId: $event->transactionId(),
                accountId: $event->accountId(),
                categoryId: $event->categoryId(),
                amount: $event->amount(),
                description: $event->description(),
                occurredAt: $event->occurredAt(),
                sequenceNumber: $sequenceNumber,
            ),
            default => throw new \LogicException(sprintf('Transactions projection cannot apply unknown event %s', $event::class)),
        };
    }

}
