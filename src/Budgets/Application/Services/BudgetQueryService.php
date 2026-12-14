<?php

namespace App\Budgets\Application\Services;

use App\Budgets\Application\Port\Out\BudgetView;
use App\Budgets\Application\Port\Out\BudgetViews;
use App\Budgets\Domain\Exceptions\BudgetNotFoundException;
use App\Budgets\Domain\ValueObjects\Period;

final class BudgetQueryService
{
    public function __construct(
        private BudgetViews $budgetViews
    )
    {
    }

    public function getByPeriod(Period $period): BudgetView
    {
        $budget = $this->budgetViews->findByPeriod($period);

        if (null === $budget) {
            throw new BudgetNotFoundException();
        }

        return $budget;
    }
}
