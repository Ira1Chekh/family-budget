<?php

declare(strict_types=1);

namespace App\Transactions\Api;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\Money;
use App\Transactions\Api\Requests\CreateTransactionRequest;
use App\Transactions\Application\Command\RecordTransactionCommand;
use App\Transactions\Application\Services\TransactionService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

final class TransactionController
{
    public function __construct(
        private TransactionService $transactionService,
    )
    {
    }

    #[Route('/transactions', name: 'transaction_save', methods: ['POST'])]
    // Malformed input is 400 here (course contract); the shared listener renders it as { "error", "message" }
    public function save(
        #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] CreateTransactionRequest $request,
    ): JsonResponse {
        $cmd = new RecordTransactionCommand(
            accountId: AccountId::fromString($request->accountId),
            amount: Money::fromString((string) $request->amount),
            reference: $request->reference,
        );

        $result = ($this->transactionService)($cmd);

        return new JsonResponse(
            [
                'transactionId' => $result->transactionId->toString(),
                'accountBalance' => (float) $result->accountBalance->amount(),
                'budgetSpent' => (float) $result->budgetSpent->amount(),
            ],
            Response::HTTP_CREATED,
        );
    }

}
