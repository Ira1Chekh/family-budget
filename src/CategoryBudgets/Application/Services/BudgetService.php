<?php

namespace App\CategoryBudgets\Application\Services;

use App\Categories\Domain\Exceptions\CategoryNotFoundException;
use App\Categories\Domain\Repository\CategoryEventStoreRepositoryInterface;
use App\CategoryBudgets\Application\Handlers\CategoryBudgetsProjectionHandler;
use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Exceptions\BudgetAlreadyDefinedException;
use App\CategoryBudgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;

final class BudgetService
{
    public function __construct(
        private BudgetEventStoreRepositoryInterface   $budgetRepository,
        private CategoryBudgetsProjectionHandler      $budgetsProjectionHandler,
        private CategoryEventStoreRepositoryInterface $categoryRepository,
    ){}

    /**
     * Design choice: a duplicate (categoryId, period) is rejected with 409 Conflict and the stored limit is kept.
     * Alternative: answer 200 with the existing budget. Rejected: a client that sent a different limit
     * would get a success although its limit was not applied.
     *
     * @throws CategoryNotFoundException
     * @throws BudgetAlreadyDefinedException
     */
    public function defineBudget(Period $period, CategoryId $categoryId, Money $limitAmount): void
    {
        // Checked on the write side (event store), so a category is usable as soon as it is created
        if ([] === $this->categoryRepository->loadEvents($categoryId)) {
            throw new CategoryNotFoundException();
        }

        if (null !== $this->budgetRepository->findByPeriodAndCategory($period, $categoryId)) {
            throw new BudgetAlreadyDefinedException();
        }

        try {
            $this->save(CategoryBudget::define($period, $categoryId, $limitAmount));
        } catch (ConcurrencyConflictException) {
            // A concurrent request defined the same budget after the check above
            throw new BudgetAlreadyDefinedException();
        }
    }

    private function save(CategoryBudget $budget): void
    {
        $storedEvents = $this->budgetRepository->saveEvents(
            period: $budget->period(),
            categoryId: $budget->categoryId(),
            newEvents: $budget->getDomainEvents(),
            expectedVersion: $budget->version()
        );
        $budget->clearDomainEvents();

        foreach ($storedEvents as $storedEvent) {
            $this->budgetsProjectionHandler->handle($storedEvent);
        }
    }
}
