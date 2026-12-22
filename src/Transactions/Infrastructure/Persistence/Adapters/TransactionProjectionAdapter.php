<?php

namespace App\Transactions\Infrastructure\Persistence\Adapters;

use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Exception\ProjectionOutOfOrderException;
use App\Transactions\Application\Port\Out\TransactionProjectionStore;
use App\Transactions\Application\Port\Out\TransactionView;
use App\Transactions\Application\Port\Out\TransactionViews;
use App\Transactions\Domain\ValueObjects\TransactionId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;

class TransactionProjectionAdapter implements TransactionProjectionStore, TransactionViews
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function insert(
        TransactionId $transactionId,
        AccountId $accountId,
        CategoryId $categoryId,
        Money $amount,
        ?string $description,
        \DateTimeImmutable $occurredAt,
        int $sequenceNumber,
    ): void {
        $affected = $this->connection->executeStatement(
            'INSERT INTO transactions_projection (transaction_id, account_id, category_id, amount, description, occurred_at, last_sequence_number)
             VALUES (:id, :accountId, :categoryId, CAST(:amount AS NUMERIC), :description, :occurredAt, :sequenceNumber)
             ON CONFLICT (transaction_id) DO NOTHING',
            [
                'id' => $transactionId->toString(),
                'accountId' => $accountId->toString(),
                'categoryId' => $categoryId->toString(),
                'amount' => $amount->amount(),
                'description' => $description,
                'occurredAt' => $occurredAt,
                'sequenceNumber' => $sequenceNumber,
            ],
            [
                'occurredAt' => Types::DATETIME_IMMUTABLE,
                'sequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($affected, $transactionId, $sequenceNumber);
    }

    public function clear(): void
    {
        $this->connection->executeStatement('DELETE FROM transactions_projection');
    }

    //now seg=1 because there is only 1 event, column last_sequence_number needed for lab 6
    private function ensureApplied(int $affected, TransactionId $transactionId, int $sequenceNumber): void
    {
        if ($affected > 0) {
            return;
        }

        $lastApplied = $this->connection->fetchOne(
            'SELECT last_sequence_number FROM transactions_projection WHERE transaction_id = :id',
            ['id' => $transactionId->toString()],
        );
        $lastApplied = false === $lastApplied ? null : (int) $lastApplied;

        if (null !== $lastApplied && $lastApplied >= $sequenceNumber) {
            return;
        }

        throw new ProjectionOutOfOrderException($transactionId->toString(), $sequenceNumber, $lastApplied);
    }

    public function getListByAccountId(AccountId $accountId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT t.transaction_id, t.account_id, t.category_id, c.name AS category_name,
                    t.amount, t.description, t.occurred_at, t.last_sequence_number
               FROM transactions_projection t
               LEFT JOIN categories_projection c ON c.category_id = t.category_id
              WHERE t.account_id = :id
              ORDER BY t.occurred_at DESC, t.transaction_id',
            ['id' => $accountId->toString()],
        );

        return array_map(self::toView(...), $rows);
    }

    private static function toView(array $row): TransactionView
    {
        return new TransactionView(
            transactionId: (string) $row['transaction_id'],
            accountId: (string) $row['account_id'],
            categoryId: (string) $row['category_id'],
            categoryName: $row['category_name'],
            amount: (string) $row['amount'],
            description: $row['description'],
            occurredAt: new \DateTimeImmutable((string) $row['occurred_at'], new \DateTimeZone('UTC')),
            version: (int) $row['last_sequence_number'],
        );
    }
}
