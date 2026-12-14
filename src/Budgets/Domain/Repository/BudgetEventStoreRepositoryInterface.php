<?php

namespace App\Budgets\Domain\Repository;

use App\Budgets\Domain\Entities\Budget;
use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\StoredEvent;

interface BudgetEventStoreRepositoryInterface
{
    public function saveEvents(BudgetId $budgetId, array $newEvents, int $expectedVersion): array;

    public function loadEvents(Period $period): array;

    public function findByPeriod(Period $period): ?Budget;

}
