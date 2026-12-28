<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Application\Port\Out;

use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;

/**
 * Write port of the category budgets read model (category_budgets_projection), keyed by (category_id, period).
 * Every method is idempotent: an event whose sequence number is already applied is a no-op.
 */
interface CategoryBudgetProjectionStore
{
    // CategoryBudgetDefined: insert the row, or on redefinition update only the limit (spent_amount and is_exceeded are kept)
    public function upsertDefinition(
        Period $period,
        CategoryId $categoryId,
        Money $limitAmount,
        int $sequenceNumber,
    ): void;

    // CategoryBudgetConsumptionRecorded: spent_amount += amount
    public function addSpending(Period $period, CategoryId $categoryId, Money $amount, int $sequenceNumber): void;

    // CategoryBudgetExceeded: is_exceeded = true; CategoryBudgetNoLongerExceeded: is_exceeded = false
    public function markExceededFlag(Period $period, CategoryId $categoryId, int $sequenceNumber, bool $isExceeded): void;

    // Removes every row; used only before a rebuild from the event stream
    public function clear(): void;

    public function closePeriod(Period $period, CategoryId $categoryId, int $sequenceNumber): void;

    public function applyCarryOver(Period $period, CategoryId $categoryId, Money $amount, int $sequenceNumber): void;

    public function refund(Period $period, CategoryId $categoryId, Money $amount, int $sequenceNumber): void;

    // BudgetRolledOver: no figures change, but the event counts as applied, so the next one is not seen as a gap
    public function advanceSequence(Period $period, CategoryId $categoryId, int $sequenceNumber): void;
}
