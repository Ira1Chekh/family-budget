<?php

namespace App\Budgets\Application\Port\Out;

use App\Budgets\Domain\ValueObjects\Period;

interface BudgetViews
{
    public function findByPeriod(Period $period): ?BudgetView;
}
