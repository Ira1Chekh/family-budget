<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure\Persistence\Adapters;

use App\Accounts\Application\Port\Out\AccountProjectionStore;
use App\Accounts\Application\Port\Out\AccountView;
use App\Accounts\Application\Port\Out\AccountViews;
use App\Accounts\Application\Port\Out\ProjectionOutOfOrderException;
use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;

/**
 * Outbound adapter for both projection ports - AccountProjectionStore (write) and AccountViews (read).
 * The only class that touches the accounts_projection table (PostgreSQL). Plain SQL through DBAL (no ORM: no identity map to go stale, and every write is a single atomic,
 * idempotent statement).
 */
final class AccountProjectionAdapter implements AccountProjectionStore, AccountViews
{
    // Matches NUMERIC(20, 4) of accounts_projection.balance
    private const int BALANCE_SCALE = 4;

    private const string SELECT_VIEW =
        'SELECT account_id, owner, balance, created_date, last_sequence_number FROM accounts_projection';

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function insertNewRow(
        AccountId $accountId,
        UserId $ownerId,
        Money $initialBalance,
        \DateTimeImmutable $occurredAt,
        int $sequenceNumber,
    ): void {
        // ON CONFLICT instead of find-then-insert: idempotent and race-free in a single statement
        $this->connection->executeStatement(
            'INSERT INTO accounts_projection (account_id, owner, balance, created_date, last_sequence_number)
             VALUES (:id, :owner, :balance, :createdDate, :sequenceNumber)
             ON CONFLICT (account_id) DO NOTHING',
            [
                'id' => $accountId->toString(),
                'owner' => $ownerId->toString(),
                'balance' => self::toDecimal($initialBalance),
                'createdDate' => $occurredAt,
                'sequenceNumber' => $sequenceNumber,
            ],
            [
                'createdDate' => Types::DATETIME_IMMUTABLE,
                'sequenceNumber' => ParameterType::INTEGER,
            ],
        );
    }

    public function applyIfNewer(AccountId $accountId, Money $delta, int $sequenceNumber): void
    {
        // Applies only the next event of the stream; the sum is computed by Postgres, so no lost update
        $updated = $this->connection->executeStatement(
            'UPDATE accounts_projection
                SET balance = balance + CAST(:delta AS NUMERIC),
                    last_sequence_number = :sequenceNumber
              WHERE account_id = :id
                AND last_sequence_number = :previousSequenceNumber',
            [
                'id' => $accountId->toString(),
                'delta' => self::toDecimal($delta),
                'sequenceNumber' => $sequenceNumber,
                'previousSequenceNumber' => $sequenceNumber - 1,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
                'previousSequenceNumber' => ParameterType::INTEGER,
            ],
        );

        if (1 === $updated) {
            return;
        }

        $lastApplied = $this->connection->fetchOne(
            'SELECT last_sequence_number FROM accounts_projection WHERE account_id = :id',
            ['id' => $accountId->toString()],
        );
        $lastApplied = false === $lastApplied ? null : (int) $lastApplied;

        // Redelivery of an event that is already applied: nothing to do
        if (null !== $lastApplied && $lastApplied >= $sequenceNumber) {
            return;
        }

        // Row missing or an earlier event not applied yet
        throw new ProjectionOutOfOrderException($accountId->toString(), $sequenceNumber, $lastApplied);
    }

    public function findById(AccountId $accountId): ?AccountView
    {
        $row = $this->connection->fetchAssociative(
            self::SELECT_VIEW.' WHERE account_id = :id',
            ['id' => $accountId->toString()],
        );

        return false === $row ? null : self::toView($row);
    }

    public function findByOwner(UserId $ownerId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            self::SELECT_VIEW.' WHERE owner = :owner ORDER BY created_date, account_id',
            ['owner' => $ownerId->toString()],
        );

        return array_map(self::toView(...), $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toView(array $row): AccountView
    {
        return new AccountView(
            accountId: (string) $row['account_id'],
            ownerId: (string) $row['owner'],
            balance: (string) $row['balance'],
            createdAt: new \DateTimeImmutable((string) $row['created_date']),
            version: (int) $row['last_sequence_number'],
        );
    }

    // Fixed-point string: never scientific notation (e.g. "1.0E-5"), rounded to the column scale
    private static function toDecimal(Money $money): string
    {
        return number_format($money->amount(), self::BALANCE_SCALE, '.', '');
    }
}
