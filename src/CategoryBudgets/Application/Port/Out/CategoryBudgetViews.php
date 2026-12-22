<?php

namespace App\CategoryBudgets\Application\Port\Out;

use App\CategoryBudgets\Domain\ValueObjects\Period;

interface CategoryBudgetViews
{
    /** @return list<CategoryBudgetView> one row per category */
    public function findByPeriod(Period $period): array;
}
