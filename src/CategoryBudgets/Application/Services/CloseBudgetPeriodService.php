<?php

namespace App\CategoryBudgets\Application\Services;

use App\CategoryBudgets\Application\Handlers\CategoryBudgetsProjectionHandler;
use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Exceptions\BudgetNotFoundException;
use App\CategoryBudgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\ValueObjects\CategoryId;
use DateTimeZone;

/**
 * Closes a budget period: opens the next period for each category and carries the unspent money over to it.
 *
 * Design choice: a new aggregate per period, with the transition driven from outside (Design A).
 * No single aggregate spans two periods, so the transition cannot live inside one of them; coordinating
 * two aggregates is the job of this application service. The domain keeps the business rule
 * (CategoryBudget::leftover() = effective limit - spent), the service only decides who is asked and in what order.
 * Alternative (Design B): one aggregate stretched across both months. Rejected: it merges two consistency
 * boundaries, so spending in December would conflict with closing November, for no benefit.
 *
 * Period boundary: a budget is identified by (categoryId, period) and never becomes the budget of another period.
 * - The next period opens at the base limit (limitAmount), not at base + carry-over, so chained closes do not
 *   compound: with a base of 500, December opens at 500 and receives 200, it does not open at 700.
 * - If the next-period budget already exists, it keeps its own limit and the carry-over is added to it.
 * - The transfer is recorded on both sides: BudgetRolledOver (outflow) and CarryOverApplied (inflow).
 *
 * Rollover policy:
 * - Positive leftover: exactly this amount is added to the next period's limit, whether that budget is new or already exists.
 * - Overspend or zero leftover: nothing is carried over, the next period starts at its base limit (no penalty).
 *   The category is still marked as closed.
 * - Closing again has no effect: each category that is already closed is skipped, with no new events.
 *
 * Known limitation: close a period only after it has ended. Closing does not block later spending in that period,
 * so money already carried over could be spent there a second time.
 *
 * Order of writes: the next period is saved first, the closing one last. If the process fails in between,
 * the category is still open and a re-run is safe: the next budget ignores a repeated carry-over from the same period.
 */
final class CloseBudgetPeriodService
{
    public function __construct(
        private BudgetEventStoreRepositoryInterface $budgetRepository,
        private CategoryBudgetsProjectionHandler $budgetsProjectionHandler,
    ){}

    // A period without budgets is not an error: the result says there was nothing to close
    public function handle(Period $period, \DateTimeImmutable $occurredAt): ClosePeriodResult
    {
        $now = $occurredAt->setTimezone(new DateTimeZone('UTC'));

        $nextPeriod = $period->next();
        $closed = [];
        $rolledOver = [];
        $alreadyClosed = [];

        $categoriesIds = $this->budgetRepository->getCategoriesIdsFromPeriod($period);

        foreach ($categoriesIds as $id) {
            $closing = $this->budgetRepository->findByPeriodAndCategory($period, CategoryId::fromString($id));
            if (empty($closing)) {
                throw new BudgetNotFoundException();
            }

            if ($closing->isClosed()) {
                $alreadyClosed[] = $id;
                continue;
            }

            $next = $this->budgetRepository->findByPeriodAndCategory($nextPeriod, CategoryId::fromString($id))
                ?? CategoryBudget::define($nextPeriod, CategoryId::fromString($id), $closing->limitAmount());

            $leftover = $closing->leftover();

            if ($leftover->isPositive()) {
                $next->applyCarryOver($period, $leftover, $now);
            }
            $this->save($next);

            $closing->close($now);
            $closing->rollOver($nextPeriod, $now);
            $this->save($closing);

            $closed[] = $id;
            if ($leftover->isPositive()) {
                $rolledOver[$id] = $leftover->amount();
            }
        }

        return new ClosePeriodResult($period, $nextPeriod, $closed, $rolledOver, $alreadyClosed);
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
