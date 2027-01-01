<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Api;

use App\CategoryBudgets\Api\Requests\ClosePeriodRequest;
use App\CategoryBudgets\Api\Requests\CreateBudgetRequest;
use App\CategoryBudgets\Api\Requests\RefundRequest;
use App\CategoryBudgets\Application\Command\RecordRefundCommand;
use App\CategoryBudgets\Application\Port\Out\CategoryBudgetView;
use App\CategoryBudgets\Application\Services\BudgetService;
use App\CategoryBudgets\Application\Services\CategoryBudgetQueryService;
use App\CategoryBudgets\Application\Services\CloseBudgetPeriodService;
use App\CategoryBudgets\Application\Services\RecordRefundService;
use App\CategoryBudgets\Domain\Exceptions\InvalidPeriodException;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Api\ActingUser;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\TransactionId;
use App\Shared\Domain\ValueObjects\UserId;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Thin HTTP layer: parses input, calls the application services, shapes the response.
 * Commands go through BudgetService, CloseBudgetPeriodService and RecordRefundService (event store), queries through CategoryBudgetQueryService (category_budgets_projection).
 */
final class BudgetController
{
    public function __construct(
        private BudgetService              $budgetService,
        private CategoryBudgetQueryService $budgetQueryService,
        private CloseBudgetPeriodService   $closeBudgetPeriodService,
        private RecordRefundService        $recordRefundService,
        private ClockInterface $clock,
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
                'isClosed' => $budget->isClosed,
            ],
            $this->budgetQueryService->getByPeriod(Period::fromString($period)),
        ));
    }

    // Always 200: "nothing to close" and "already closed" are outcomes, not errors
    #[Route('/budgets/close-period', name: 'budget_close_period', methods: ['POST'])]
    public function closePeriod(
        #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] ClosePeriodRequest $request
    ): JsonResponse
    {
        $period = Period::fromString($request->period);

        $result = $this->closeBudgetPeriodService->handle($period, $this->clock->now());

        return new JsonResponse([
            'outcome' => $result->outcome(),
            'period' => $result->period->toString(),
            'nextPeriod' => $result->nextPeriod->toString(),
            'closed' => $result->closed,
            // Cast so that an empty map is {} in JSON, not []
            'rolledOver' => (object) array_map(floatval(...), $result->rolledOver),
            'alreadyClosed' => $result->alreadyClosed,
        ]);
    }

    #[Route('/budgets/refund', name: 'budget_refund', methods: ['POST'])]
    public function refund(
        #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] RefundRequest $request,
        #[ActingUser] UserId $authId
    ): JsonResponse
    {
        $cmd = new RecordRefundCommand(
            transactionId: TransactionId::fromString($request->transactionId),
            ownerId: $authId,
            amount: Money::fromString((string) $request->amount),
            occurredAt: $this->clock->now(),
        );

        $result = $this->recordRefundService->handle($cmd);

        return new JsonResponse([
            'transactionId' => $result->transactionId->toString(),
            'accountId' => $result->accountId->toString(),
            'categoryId' => $result->categoryId->toString(),
            'period' => $result->period->toString(),
        ]);

    }
}
