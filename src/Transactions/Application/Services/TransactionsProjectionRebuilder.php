<?php

declare(strict_types=1);

namespace App\Transactions\Application\Services;

use App\Transactions\Application\Handlers\TransactionProjectionHandler;
use App\Transactions\Application\Port\Out\TransactionProjectionStore;
use App\Transactions\Domain\Repository\TransactionEventStoreRepositoryInterface;

/**
 * Rebuilds the transactions read model from zero by replaying every stored event through
 * the same handler that serves live writes. Single-instance recipe: run it while the application is stopped.
 */
final class TransactionsProjectionRebuilder
{
    public function __construct(
        private TransactionEventStoreRepositoryInterface $transactionRepository,
        private TransactionProjectionStore $projectionStore,
        private TransactionProjectionHandler $projectionHandler,
    ) {
    }

    // Returns the number of replayed events
    public function rebuild(): int
    {
        $this->projectionStore->clear();

        $replayed = 0;
        foreach ($this->transactionRepository->loadAll() as $storedEvent) {
            $this->projectionHandler->handle($storedEvent);
            ++$replayed;
        }

        return $replayed;
    }
}
