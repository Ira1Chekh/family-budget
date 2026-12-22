<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Application\Services;

use App\CategoryBudgets\Application\Handlers\CategoryBudgetsProjectionHandler;
use App\CategoryBudgets\Application\Port\Out\CategoryBudgetProjectionStore;
use App\CategoryBudgets\Domain\Repository\BudgetEventStoreRepositoryInterface;

/**
 * Rebuilds the category budgets read model from zero by replaying every stored event through
 * the same handler that serves live writes. Single-instance recipe: run it while the application is stopped.
 */
final class CategoryBudgetsProjectionRebuilder
{
    public function __construct(
        private BudgetEventStoreRepositoryInterface $budgetRepository,
        private CategoryBudgetProjectionStore $projectionStore,
        private CategoryBudgetsProjectionHandler $projectionHandler,
    ) {
    }

    // Returns the number of replayed events
    public function rebuild(): int
    {
        $this->projectionStore->clear();

        $replayed = 0;
        foreach ($this->budgetRepository->loadAll() as $storedEvent) {
            $this->projectionHandler->handle($storedEvent);
            ++$replayed;
        }

        return $replayed;
    }
}
