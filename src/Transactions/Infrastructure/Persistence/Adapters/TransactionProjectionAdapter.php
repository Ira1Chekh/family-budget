<?php

namespace App\Transactions\Infrastructure\Persistence\Adapters;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Exception\ProjectionOutOfOrderException;
use App\Transactions\Application\Port\Out\TransactionProjectionStore;
use App\Transactions\Domain\ValueObjects\TransactionId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;

class TransactionProjectionAdapter implements TransactionProjectionStore
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function upsert(
        TransactionId $transactionId,
        AccountId $accountId,
        Money $amount,
        ?string $reference,
        \DateTimeImmutable $occurredAt,
        int $sequenceNumber,
    ): void {
        $affected = $this->connection->executeStatement(
            'INSERT INTO transactions_projection (transaction_id, account_id, amount, reference, created_date, last_sequence_number)
             VALUES (:id, :accountId, CAST(:amount AS NUMERIC), :reference, :createdDate, :sequenceNumber)
             ON CONFLICT (transaction_id) DO NOTHING',
            [
                'id' => $transactionId->toString(),
                'accountId' => $accountId->toString(),
                'amount' => $amount->amount(),
                'reference' => $reference,
                'createdDate' => $occurredAt,
                'sequenceNumber' => $sequenceNumber,
            ],
            [
                'createdDate' => Types::DATETIME_IMMUTABLE,
                'sequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($affected, $transactionId, $sequenceNumber);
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
}
