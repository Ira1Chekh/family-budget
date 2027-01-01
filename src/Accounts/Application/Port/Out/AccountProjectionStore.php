<?php

declare(strict_types=1);

namespace App\Accounts\Application\Port\Out;

use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use App\Shared\Exception\ProjectionOutOfOrderException;

/**
 * Write side of the accounts read model. Every method must be idempotent, so the same event can be applied
 * again safely (projection rebuild now, at-least-once delivery once events go through Kafka).
 */
interface AccountProjectionStore
{
    // Creates the row for a new account; a repeated delivery of the same event is a no-op
    public function insertNewRow(
        AccountId $accountId,
        UserId $ownerId,
        Money $initialBalance,
        \DateTimeImmutable $occurredAt,
        int $sequenceNumber,
    ): void;

    /**
     * Adds $delta (negative for a withdrawal) to the balance if $sequenceNumber is the next event of the stream.
     * An already applied event is ignored.
     *
     * @throws ProjectionOutOfOrderException when an earlier event of the stream has not been applied yet
     */
    public function applyIfNewer(AccountId $accountId, Money $delta, int $sequenceNumber): void;

    public function addOwner(AccountId $accountId, UserId $newOwnerId, int $sequenceNumber): void;
}
