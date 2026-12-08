<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure\Persistence\Adapters;

use App\Accounts\Application\Port\Out\IdempotencyKeyStore;
use App\Accounts\Application\Port\Out\IdempotencyRecord;
use App\Accounts\Domain\ValueObjects\AccountId;
use Doctrine\DBAL\Connection;

/**
 * Outbound adapter for IdempotencyKeyStore - the only class that touches the idempotency_keys table (PostgreSQL).
 * The primary key on "key" is what makes reserve() safe under concurrent retries.
 */
final class IdempotencyKeyAdapter implements IdempotencyKeyStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function reserve(string $key, string $requestHash): bool
    {
        return 1 === $this->connection->executeStatement(
            'INSERT INTO idempotency_keys (key, request_hash) VALUES (:key, :hash) ON CONFLICT (key) DO NOTHING',
            ['key' => $key, 'hash' => $requestHash],
        );
    }

    public function find(string $key): ?IdempotencyRecord
    {
        $row = $this->connection->fetchAssociative(
            'SELECT request_hash, account_id FROM idempotency_keys WHERE key = :key',
            ['key' => $key],
        );

        if (false === $row) {
            return null;
        }

        return new IdempotencyRecord(
            requestHash: (string) $row['request_hash'],
            accountId: null === $row['account_id'] ? null : AccountId::fromString((string) $row['account_id']),
        );
    }

    public function complete(string $key, AccountId $accountId): void
    {
        $this->connection->executeStatement(
            'UPDATE idempotency_keys SET account_id = :accountId WHERE key = :key',
            ['key' => $key, 'accountId' => $accountId->toString()],
        );
    }

    public function release(string $key): void
    {
        // Only an unfinished reservation: a completed key must keep pointing to its account
        $this->connection->executeStatement(
            'DELETE FROM idempotency_keys WHERE key = :key AND account_id IS NULL',
            ['key' => $key],
        );
    }
}
