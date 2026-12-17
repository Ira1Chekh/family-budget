<?php

namespace App\Transactions\Domain\Repository;

use App\Transactions\Domain\ValueObjects\TransactionId;

interface TransactionEventStoreRepositoryInterface
{
    public function saveEvents(TransactionId $transactionId, array $newEvents, int $expectedVersion): array;

    public function loadEvents(TransactionId $transactionId): array;

}
