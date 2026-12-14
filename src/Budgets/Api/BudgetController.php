<?php

declare(strict_types=1);

namespace App\Budgets\Api;

use App\Budgets\Api\Requests\CreateBudgetRequest;
use App\Budgets\Application\Services\BudgetQueryService;
use App\Budgets\Application\Services\BudgetService;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\ValueObjects\Money;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Thin HTTP layer: parses input, calls the application services, shapes the response.
 * Commands go through BudgetService (event store), queries through BudgetQueryService (budgets_projection).
 */
final class BudgetController
{
    public function __construct(
        private BudgetService $budgetService,
        private BudgetQueryService $budgetQueryService,
    ) {
    }

    /**
     * Design choice: (Lab 4 Q4) duplicate POST for the same period.
     * A second POST /budgets for a period that already has a budget is allowed and treated as a redefinition
     * (upsert): it emits a new BudgetDefined for the same budget, the projection upserts the row by period,
     * amountSpent is kept, and the client gets 201 with the same budgetId. Repeating the same request leaves the
     * same state, so the endpoint is idempotent and a client can safely retry it.
     * Alternative: answer 409 Conflict when the period already has a budget and require a separate
     * "update limit" endpoint. Rejected for this course: changing a monthly limit is a normal user action,
     * not a conflict, and it would force clients to know whether the budget already exists.
     */
    #[Route('/budgets', name: 'budget_save', methods: ['POST'])]
    public function save(#[MapRequestPayload] CreateBudgetRequest $request): JsonResponse
    {
        $period = Period::fromString($request->period);

        $budgetId = $this->budgetService->defineBudget(
            period: $period,
            limitAmount: Money::fromString((string) $request->limitAmount),
        );

        return new JsonResponse(
            ['budgetId' => $budgetId->toString(), 'period' => $period->toString()],
            201,
            ['Location' => '/budgets/'.$period->toString()],
        );
    }

    // Reads the projection only: never loads the aggregate, never replays events
    #[Route('/budgets/{period}', name: 'budget_show', methods: ['GET'])]
    public function show(string $period): JsonResponse
    {
        // An invalid period throws InvalidPeriodException, answered with 400 by the shared error mapping
        $budgetView = $this->budgetQueryService->getByPeriod(Period::fromString($period));

        // Amounts travel as JSON numbers (the contract); a JSON number is a double anyway, exact up to ~15 digits
        return new JsonResponse([
            'period' => $budgetView->period,
            'limitAmount' => (float) $budgetView->limitAmount,
            'amountSpent' => (float) $budgetView->spentAmount,
            'isExceeded' => $budgetView->isExceeded,
        ]);
    }
}
