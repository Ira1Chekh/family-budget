<?php

declare(strict_types=1);

namespace App\Budgets\Application\Port\Out;

use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\ValueObjects\Money;

/**
 * Write port of the budgets read model (budgets_projection), keyed by period.
 * Every method is idempotent: an event whose sequence number is already applied is a no-op.
 */
interface BudgetProjectionStore
{
    // BudgetDefined: insert the row, or on redefinition update only the limit (spent_amount and is_exceeded are kept)
    public function upsertDefinition(
        Period $period,
        BudgetId $budgetId,
        Money $limitAmount,
        int $sequenceNumber,
    ): void;

    // BudgetConsumptionRecorded: spent_amount += amount
    public function addSpending(Period $period, Money $amount, int $sequenceNumber): void;

    // BudgetExceeded: is_exceeded = true; BudgetNoLongerExceeded: is_exceeded = false
    public function markExceededFlag(Period $period, int $sequenceNumber, bool $isExceeded): void;
}
