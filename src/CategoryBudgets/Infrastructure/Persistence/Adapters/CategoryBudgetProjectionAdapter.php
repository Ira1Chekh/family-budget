<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Infrastructure\Persistence\Adapters;

use App\CategoryBudgets\Application\Port\Out\CategoryBudgetProjectionStore;
use App\CategoryBudgets\Application\Port\Out\CategoryBudgetView;
use App\CategoryBudgets\Application\Port\Out\CategoryBudgetViews;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Exception\ProjectionOutOfOrderException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Outbound adapter for both projection ports - CategoryBudgetProjectionStore (write) and CategoryBudgetViews (read).
 * The only class that touches the category_budgets_projection table (PostgreSQL). Plain SQL through DBAL, the same as
 * AccountProjectionAdapter: every write is a single atomic, idempotent statement.
 *
 * There is no separate BudgetsProjectionRepository: with plain SQL it would only forward calls one-to-one,
 * so the adapter itself plays that role (the port is the contract, the adapter is its persistence implementation).
 *
 * Idempotency: every write applies only the next event of the stream (last_sequence_number = seq - 1).
 * This is stricter than "last_sequence_number < seq" from the task: a redelivered event is still a no-op,
 * and in addition a gap (an earlier event not applied yet) is detected and reported instead of silently skipped.
 */
final class CategoryBudgetProjectionAdapter implements CategoryBudgetProjectionStore, CategoryBudgetViews
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function upsertDefinition(
        Period $period,
        CategoryId $categoryId,
        Money $limitAmount,
        int $sequenceNumber,
    ): void {
        // First definition inserts the row (spent_amount and is_exceeded take their defaults 0/false).
        // Redefinition updates only the limit, and never touches spent_amount.
        $affected = $this->connection->executeStatement(
            'INSERT INTO category_budgets_projection (period, category_id, limit_amount, last_sequence_number)
             VALUES (:period, :categoryId, CAST(:limitAmount AS NUMERIC), :sequenceNumber)
             ON CONFLICT (period, category_id) DO UPDATE SET
                 limit_amount = EXCLUDED.limit_amount,
                 last_sequence_number = EXCLUDED.last_sequence_number
             WHERE category_budgets_projection.last_sequence_number = EXCLUDED.last_sequence_number - 1',
            [
                'period' => $period->toString(),
                'categoryId' => $categoryId->toString(),
                'limitAmount' => $limitAmount->amount(),
                'sequenceNumber' => $sequenceNumber,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($affected, $period, $categoryId, $sequenceNumber);
    }

    public function addSpending(Period $period, CategoryId $categoryId, Money $amount, int $sequenceNumber): void
    {
        // The sum is computed by Postgres, so no lost update
        $updated = $this->connection->executeStatement(
            'UPDATE category_budgets_projection
                SET spent_amount = spent_amount + CAST(:amount AS NUMERIC),
                    last_sequence_number = :sequenceNumber
              WHERE period = :period
                AND category_id = :categoryId
                AND last_sequence_number = :previousSequenceNumber',
            [
                'period' => $period->toString(),
                'categoryId' => $categoryId->toString(),
                'amount' => $amount->amount(),
                'sequenceNumber' => $sequenceNumber,
                'previousSequenceNumber' => $sequenceNumber - 1,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
                'previousSequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($updated, $period, $categoryId, $sequenceNumber);
    }

    public function markExceededFlag(Period $period, CategoryId $categoryId, int $sequenceNumber, bool $isExceeded): void
    {
        $updated = $this->connection->executeStatement(
            'UPDATE category_budgets_projection
                SET is_exceeded = :isExceeded,
                    last_sequence_number = :sequenceNumber
              WHERE period = :period
                AND category_id = :categoryId
                AND last_sequence_number = :previousSequenceNumber',
            [
                'period' => $period->toString(),
                'categoryId' => $categoryId->toString(),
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

        $this->ensureApplied($updated, $period, $categoryId, $sequenceNumber);
    }

    public function clear(): void
    {
        $this->connection->executeStatement('DELETE FROM category_budgets_projection');
    }

    public function findByPeriod(Period $period): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT period, category_id, limit_amount, spent_amount, limit_amount - spent_amount AS remaining_amount,
                    is_exceeded, is_closed, last_sequence_number
               FROM category_budgets_projection
              WHERE period = :period
              ORDER BY category_id',
            ['period' => $period->toString()],
        );

        return array_map(self::toView(...), $rows);
    }

    // Nothing written: either a redelivery (already applied, a no-op) or an earlier event is missing (an error)
    private function ensureApplied(int $affected, Period $period, CategoryId $categoryId, int $sequenceNumber): void
    {
        if ($affected > 0) {
            return;
        }

        $lastApplied = $this->connection->fetchOne(
            'SELECT last_sequence_number FROM category_budgets_projection
                            WHERE period = :period AND category_id = :categoryId',
            ['period' => $period->toString(), 'categoryId' => $categoryId->toString()],
        );
        $lastApplied = false === $lastApplied ? null : (int) $lastApplied;

        if (null !== $lastApplied && $lastApplied >= $sequenceNumber) {
            return;
        }

        throw new ProjectionOutOfOrderException($period->toString().' '.$categoryId->toString(), $sequenceNumber, $lastApplied);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toView(array $row): CategoryBudgetView
    {
        return new CategoryBudgetView(
            period: (string) $row['period'],
            categoryId: (string) $row['category_id'],
            limitAmount: (string) $row['limit_amount'],
            spentAmount: (string) $row['spent_amount'],
            remainingAmount: (string) $row['remaining_amount'],
            isExceeded: (bool) $row['is_exceeded'],
            isClosed: (bool) $row['is_closed'],
            version: (int) $row['last_sequence_number'],
        );
    }

    public function closePeriod(Period $period, CategoryId $categoryId, int $sequenceNumber): void
    {
        $updated = $this->connection->executeStatement(
            'UPDATE category_budgets_projection
                SET is_closed = true,
                    last_sequence_number = :sequenceNumber
              WHERE period = :period
                AND category_id = :categoryId
                AND last_sequence_number = :previousSequenceNumber',
            [
                'period' => $period->toString(),
                'categoryId' => $categoryId->toString(),
                'sequenceNumber' => $sequenceNumber,
                'previousSequenceNumber' => $sequenceNumber - 1,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
                'previousSequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($updated, $period, $categoryId, $sequenceNumber);
    }

    public function applyCarryOver(Period $period, CategoryId $categoryId, Money $amount, int $sequenceNumber): void
    {
        $updated = $this->connection->executeStatement(
            'UPDATE category_budgets_projection
                SET limit_amount = limit_amount + CAST(:amount AS NUMERIC),
                    last_sequence_number = :sequenceNumber
              WHERE period = :period
                AND category_id = :categoryId
                AND last_sequence_number = :previousSequenceNumber',
            [
                'period' => $period->toString(),
                'categoryId' => $categoryId->toString(),
                'amount' => $amount->amount(),
                'sequenceNumber' => $sequenceNumber,
                'previousSequenceNumber' => $sequenceNumber - 1,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
                'previousSequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($updated, $period, $categoryId, $sequenceNumber);
    }

    public function refund(Period $period, CategoryId $categoryId, Money $amount, int $sequenceNumber): void
    {
        $updated = $this->connection->executeStatement(
            'UPDATE category_budgets_projection
                SET spent_amount = spent_amount - CAST(:amount AS NUMERIC),
                    last_sequence_number = :sequenceNumber
              WHERE period = :period
                AND category_id = :categoryId
                AND last_sequence_number = :previousSequenceNumber',
            [
                'period' => $period->toString(),
                'categoryId' => $categoryId->toString(),
                'amount' => $amount->amount(),
                'sequenceNumber' => $sequenceNumber,
                'previousSequenceNumber' => $sequenceNumber - 1,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
                'previousSequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($updated, $period, $categoryId, $sequenceNumber);
    }

    public function advanceSequence(Period $period, CategoryId $categoryId, int $sequenceNumber): void
    {
        $updated = $this->connection->executeStatement(
            'UPDATE category_budgets_projection
                SET last_sequence_number = :sequenceNumber
              WHERE period = :period
                AND category_id = :categoryId
                AND last_sequence_number = :previousSequenceNumber',
            [
                'period' => $period->toString(),
                'categoryId' => $categoryId->toString(),
                'sequenceNumber' => $sequenceNumber,
                'previousSequenceNumber' => $sequenceNumber - 1,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
                'previousSequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($updated, $period, $categoryId, $sequenceNumber);
    }
}
