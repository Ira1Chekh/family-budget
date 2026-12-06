<?php

declare(strict_types=1);

namespace App\Accounts\Domain\Repository;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;

interface AccountEventStoreRepositoryInterface
{
    /**
     * Appends the new events for that account.
     *
     * @param list<DomainEvent> $newEvents
     * @param int $expectedVersion the loaded version of the aggregate the events came from (0 for a new account)
     *
     * @return list<StoredEvent> the appended events
     *
     * @throws ConcurrencyConflictException if the stream's current version differs from $expectedVersion;
     *                                      nothing is stored in that case
     */
    public function saveEvents(AccountId $accountId, array $newEvents, int $expectedVersion): array;

    /**
     * @return list<StoredEvent> that account's events in order
     */
    public function loadEvents(AccountId $accountId): array;
}
