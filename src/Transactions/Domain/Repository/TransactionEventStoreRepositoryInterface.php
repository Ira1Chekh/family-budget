<?php

namespace App\Transactions\Domain\Repository;

use App\Shared\Domain\Event\StoredEvent;
use App\Transactions\Domain\ValueObjects\TransactionId;

interface TransactionEventStoreRepositoryInterface
{
    public function saveEvents(TransactionId $transactionId, array $newEvents, int $expectedVersion): array;

    public function loadEvents(TransactionId $transactionId): array;

    /**
     * Every stored transaction event, ordered by sequence number within each stream.
     * Used to rebuild the read model from zero.
     *
     * @return iterable<StoredEvent>
     */
    public function loadAll(): iterable;

}
