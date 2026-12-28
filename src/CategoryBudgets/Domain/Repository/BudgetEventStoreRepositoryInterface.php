<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Domain\Repository;

use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\CategoryId;

interface BudgetEventStoreRepositoryInterface
{
    public function saveEvents(Period $period, CategoryId $categoryId, array $newEvents, int $expectedVersion): array;

    public function loadEvents(Period $period, CategoryId $categoryId): array;

    /**
     * Every stored event of every category budget, ordered by sequence number within each stream.
     * Used to rebuild the read model from zero.
     *
     * @return iterable<StoredEvent>
     */
    public function loadAll(): iterable;

    public function findByPeriodAndCategory(Period $period, CategoryId $categoryId): ?CategoryBudget;

    public function getCategoriesIdsFromPeriod(Period $period): array;
}
