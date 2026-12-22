<?php

namespace App\CategoryBudgets\Application\Services;

use App\CategoryBudgets\Application\Port\Out\CategoryBudgetView;
use App\CategoryBudgets\Application\Port\Out\CategoryBudgetViews;
use App\CategoryBudgets\Domain\ValueObjects\Period;

final class CategoryBudgetQueryService
{
    public function __construct(
        private CategoryBudgetViews $budgetViews
    )
    {
    }

    /** @return list<CategoryBudgetView> empty when no budget is defined for the period */
    public function getByPeriod(Period $period): array
    {
        return $this->budgetViews->findByPeriod($period);
    }
}
