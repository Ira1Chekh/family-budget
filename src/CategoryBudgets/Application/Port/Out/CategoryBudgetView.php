<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Application\Port\Out;

/**
 * One row of the budgets read model, as returned by CategoryBudgetViews.
 * Amounts are decimal strings (exact, as stored in NUMERIC), not floats.
 */
final readonly class CategoryBudgetView
{
    public function __construct(
        public string $period,
        public string $categoryId,
        public string $limitAmount,
        public string $spentAmount,
        // Negative when the budget is exceeded: overspending is allowed and flagged
        public string $remainingAmount,
        public bool $isExceeded,
        public bool $isClosed,
        // Sequence number of the last event applied to this row
        public int $version,
    ) {
    }
}
