<?php

declare(strict_types=1);

namespace App\Transactions\Api;

use App\Shared\Api\ActingUser;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use App\Transactions\Api\Requests\CreateTransactionRequest;
use App\Transactions\Application\Command\RecordTransactionCommand;
use App\Transactions\Application\Port\Out\TransactionView;
use App\Transactions\Application\Services\TransactionQueryService;
use App\Transactions\Application\Services\TransactionService;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

final class TransactionController
{
    public function __construct(
        private TransactionService $transactionService,
        private TransactionQueryService $transactionQueryService,
        private ClockInterface $clock,
    )
    {
    }

    #[Route('/transactions', name: 'transaction_save', methods: ['POST'])]
    // Malformed input is 400 here (course contract); the shared listener renders it as { "error", "message" }
    public function save(
        #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] CreateTransactionRequest $request,
        #[ActingUser] UserId $authId
    ): JsonResponse {
        $cmd = new RecordTransactionCommand(
            accountId: AccountId::fromString($request->accountId),
            categoryId: CategoryId::fromString($request->categoryId),
            ownerId: $authId,
            amount: Money::fromString((string) $request->amount),
            description: $request->description,
            occurredAt: $this->clock->now(),
        );

        $result = ($this->transactionService)($cmd);

        $body = [
            'transactionId' => $result->transactionId->toString(),
            'accountBalance' => (float) $result->accountBalance->amount(),
        ];
        // No budget for this category and period: the response has no budget figures
        if (null !== $result->budgetSpent) {
            $body['budgetSpent'] = (float) $result->budgetSpent->amount();
        }

        return new JsonResponse($body, Response::HTTP_CREATED);
    }

    #[Route('/accounts/{id}/transactions', name: 'account_transactions_list', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function getAccountTransactions(string $id, #[ActingUser] UserId $authId): JsonResponse
    {
        $transactions = $this->transactionQueryService->getListByAccountId(AccountId::fromString($id), $authId);

        return new JsonResponse(array_map(
            static fn (TransactionView $transaction): array => [
                'transactionId' => $transaction->transactionId,
                'accountId' => $transaction->accountId,
                'categoryId' => $transaction->categoryId,
                'categoryName' => $transaction->categoryName,
                'amount' => (float) $transaction->amount,
                'description' => $transaction->description,
                'occurredAt' => $transaction->occurredAt->format(\DATE_ATOM),
            ],
            $transactions,
        ));
    }

}
