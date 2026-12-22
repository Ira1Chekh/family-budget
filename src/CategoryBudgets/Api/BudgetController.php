<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Api;

use App\CategoryBudgets\Api\Requests\CreateBudgetRequest;
use App\CategoryBudgets\Application\Port\Out\CategoryBudgetView;
use App\CategoryBudgets\Application\Services\BudgetService;
use App\CategoryBudgets\Application\Services\CategoryBudgetQueryService;
use App\CategoryBudgets\Domain\Exceptions\InvalidPeriodException;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Thin HTTP layer: parses input, calls the application services, shapes the response.
 * Commands go through BudgetService (event store), queries through CategoryBudgetQueryService (category_budgets_projection).
 */
final class BudgetController
{
    public function __construct(
        private BudgetService              $budgetService,
        private CategoryBudgetQueryService $budgetQueryService,
    ) {
    }

    // A duplicate (categoryId, period) is answered with 409, see BudgetService::defineBudget
    #[Route('/budgets', name: 'budget_save', methods: ['POST'])]
    public function save(
        #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] CreateBudgetRequest $request,
    ): JsonResponse {
        $period = Period::fromString($request->period);
        $categoryId = CategoryId::fromString($request->categoryId);

        $this->budgetService->defineBudget(
            period: $period,
            categoryId: $categoryId,
            limitAmount: Money::fromString((string) $request->limit),
        );

        return new JsonResponse(
            ['categoryId' => $categoryId->toString(), 'period' => $period->toString()],
            Response::HTTP_CREATED,
            ['Location' => '/budgets?period='.$period->toString()],
        );
    }

    // Reads the projection only: never loads the aggregate, never replays events
    #[Route('/budgets', name: 'budget_list', methods: ['GET'])]
    public function list(
        #[MapQueryParameter(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ?string $period = null,
    ): JsonResponse {
        // A missing or invalid period is answered with 400 by the shared error mapping
        if (null === $period) {
            throw new InvalidPeriodException('Query parameter "period" is required, expected YYYY-MM');
        }

        // Amounts travel as JSON numbers (the contract); a JSON number is a double anyway, exact up to ~15 digits
        return new JsonResponse(array_map(
            static fn (CategoryBudgetView $budget): array => [
                'categoryId' => $budget->categoryId,
                'period' => $budget->period,
                'limit' => (float) $budget->limitAmount,
                'spent' => (float) $budget->spentAmount,
                'remaining' => (float) $budget->remainingAmount,
                'isExceeded' => $budget->isExceeded,
            ],
            $this->budgetQueryService->getByPeriod(Period::fromString($period)),
        ));
    }
}
