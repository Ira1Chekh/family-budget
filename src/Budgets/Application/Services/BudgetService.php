<?php

namespace App\Budgets\Application\Services;

use App\Budgets\Application\Handlers\BudgetsProjectionHandler;
use App\Budgets\Domain\Entities\Budget;
use App\Budgets\Domain\Exceptions\BudgetNotFoundException;
use App\Budgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\ValueObjects\Money;

final class BudgetService
{
    public function __construct(
        private BudgetEventStoreRepositoryInterface $budgetRepository,
        private BudgetsProjectionHandler $budgetsProjectionHandler,
    ){}

    public function defineBudget(Period $period, Money $limitAmount): BudgetId
    {
        $budget = $this->budgetRepository->findByPeriod($period);

        if (null === $budget) {
            $budget = Budget::define($period, $limitAmount);
        } else {
            $budget->setBudget($period, $limitAmount);
        }

        $budgetId = $budget->budgetId();
        $this->save($budgetId, $budget);

        return $budgetId;
    }

    public function recordSpending(Period $period, Money $amount): void
    {
        //loads the budget for period, calls recordSpending, persists new events.
        // If no budget exists for period, it returns a budget-not-found domain error (e.g. BudgetNotFoundException)
        // and persists nothing — no events, no projection write. Never silently create a budget or skip the spend.
        $budget = $this->budgetRepository->findByPeriod($period) ?? throw new BudgetNotFoundException();
        $budget->recordSpending($amount);
        $this->save($budget->budgetId(), $budget);
    }

    private function save(BudgetId $budgetId, Budget $budget): void
    {
        $storedEvents = $this->budgetRepository->saveEvents(
            budgetId: $budgetId,
            newEvents: $budget->getDomainEvents(),
            expectedVersion: $budget->version()
        );
        $budget->clearDomainEvents();

        foreach ($storedEvents as $storedEvent) {
            $this->budgetsProjectionHandler->handle($storedEvent);
        }
    }
}
