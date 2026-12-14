<?php

declare(strict_types=1);

namespace App\Budgets\Application\Port\Out;

/**
 * One row of the budgets read model, as returned by BudgetViews.
 * Amounts are decimal strings (exact, as stored in NUMERIC), not floats.
 */
final readonly class BudgetView
{
    public function __construct(
        public string $period,
        public string $budgetId,
        public string $limitAmount,
        public string $spentAmount,
        public bool $isExceeded,
        // Sequence number of the last event applied to this row
        public int $version,
    ) {
    }
}
