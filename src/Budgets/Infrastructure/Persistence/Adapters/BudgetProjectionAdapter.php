<?php

declare(strict_types=1);

namespace App\Budgets\Infrastructure\Persistence\Adapters;

use App\Budgets\Application\Port\Out\BudgetProjectionStore;
use App\Budgets\Application\Port\Out\BudgetView;
use App\Budgets\Application\Port\Out\BudgetViews;
use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Exception\ProjectionOutOfOrderException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Outbound adapter for both projection ports - BudgetProjectionStore (write) and BudgetViews (read).
 * The only class that touches the budgets_projection table (PostgreSQL). Plain SQL through DBAL, the same as
 * AccountProjectionAdapter: every write is a single atomic, idempotent statement.
 *
 * There is no separate BudgetsProjectionRepository: with plain SQL it would only forward calls one-to-one,
 * so the adapter itself plays that role (the port is the contract, the adapter is its persistence implementation).
 *
 * Idempotency: every write applies only the next event of the stream (last_sequence_number = seq - 1).
 * This is stricter than "last_sequence_number < seq" from the task: a redelivered event is still a no-op,
 * and in addition a gap (an earlier event not applied yet) is detected and reported instead of silently skipped.
 */
final class BudgetProjectionAdapter implements BudgetProjectionStore, BudgetViews
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function upsertDefinition(
        Period $period,
        BudgetId $budgetId,
        Money $limitAmount,
        int $sequenceNumber,
    ): void {
        // First definition inserts the row (spent_amount and is_exceeded take their defaults 0/false).
        // Redefinition updates only the limit, and never touches spent_amount.
        $affected = $this->connection->executeStatement(
            'INSERT INTO budgets_projection (period, budget_id, limit_amount, last_sequence_number)
             VALUES (:period, :id, CAST(:limitAmount AS NUMERIC), :sequenceNumber)
             ON CONFLICT (period) DO UPDATE SET
                 budget_id = EXCLUDED.budget_id,
                 limit_amount = EXCLUDED.limit_amount,
                 last_sequence_number = EXCLUDED.last_sequence_number
             WHERE budgets_projection.last_sequence_number = EXCLUDED.last_sequence_number - 1',
            [
                'period' => $period->toString(),
                'id' => $budgetId->toString(),
                'limitAmount' => $limitAmount->amount(),
                'sequenceNumber' => $sequenceNumber,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($affected, $period, $sequenceNumber);
    }

    public function addSpending(Period $period, Money $amount, int $sequenceNumber): void
    {
        // The sum is computed by Postgres, so no lost update
        $updated = $this->connection->executeStatement(
            'UPDATE budgets_projection
                SET spent_amount = spent_amount + CAST(:amount AS NUMERIC),
                    last_sequence_number = :sequenceNumber
              WHERE period = :period
                AND last_sequence_number = :previousSequenceNumber',
            [
                'period' => $period->toString(),
                'amount' => $amount->amount(),
                'sequenceNumber' => $sequenceNumber,
                'previousSequenceNumber' => $sequenceNumber - 1,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
                'previousSequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($updated, $period, $sequenceNumber);
    }

    public function markExceededFlag(Period $period, int $sequenceNumber, bool $isExceeded): void
    {
        $updated = $this->connection->executeStatement(
            'UPDATE budgets_projection
                SET is_exceeded = :isExceeded,
                    last_sequence_number = :sequenceNumber
              WHERE period = :period
                AND last_sequence_number = :previousSequenceNumber',
            [
                'period' => $period->toString(),
                'sequenceNumber' => $sequenceNumber,
                'previousSequenceNumber' => $sequenceNumber - 1,
                'isExceeded' => $isExceeded,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
                'previousSequenceNumber' => ParameterType::INTEGER,
                // Without an explicit type PDO sends false as '' and PostgreSQL rejects it as a boolean
                'isExceeded' => ParameterType::BOOLEAN,
            ],
        );

        $this->ensureApplied($updated, $period, $sequenceNumber);
    }

    public function findByPeriod(Period $period): ?BudgetView
    {
        $row = $this->connection->fetchAssociative(
            'SELECT period, budget_id, limit_amount, spent_amount, is_exceeded, last_sequence_number
               FROM budgets_projection
              WHERE period = :period',
            ['period' => $period->toString()],
        );

        return false === $row ? null : self::toView($row);
    }

    // Nothing written: either a redelivery (already applied, a no-op) or an earlier event is missing (an error)
    private function ensureApplied(int $affected, Period $period, int $sequenceNumber): void
    {
        if ($affected > 0) {
            return;
        }

        $lastApplied = $this->connection->fetchOne(
            'SELECT last_sequence_number FROM budgets_projection WHERE period = :period',
            ['period' => $period->toString()],
        );
        $lastApplied = false === $lastApplied ? null : (int) $lastApplied;

        if (null !== $lastApplied && $lastApplied >= $sequenceNumber) {
            return;
        }

        throw new ProjectionOutOfOrderException($period->toString(), $sequenceNumber, $lastApplied);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toView(array $row): BudgetView
    {
        return new BudgetView(
            period: (string) $row['period'],
            budgetId: (string) $row['budget_id'],
            limitAmount: (string) $row['limit_amount'],
            spentAmount: (string) $row['spent_amount'],
            isExceeded: (bool) $row['is_exceeded'],
            version: (int) $row['last_sequence_number'],
        );
    }
}
