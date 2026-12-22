<?php

declare(strict_types=1);

namespace App\Accounts\Api;

use App\Accounts\Api\Requests\CreateAccountRequest;
use App\Accounts\Api\Requests\UpdateAccountRequest;
use App\Accounts\Application\Services\AccountQueryService;
use App\Accounts\Application\Services\AccountService;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

final class AccountController
{
    public function __construct(
        private AccountService $accountService,
        private AccountQueryService $accountQueryService,
    )
    {
    }

    private const string IDEMPOTENCY_HEADER = 'Idempotency-Key';
    private const int IDEMPOTENCY_KEY_MAX_LENGTH = 255;

    #[Route('/accounts', name: 'account_save', methods: ['POST'])]
    public function save(#[MapRequestPayload(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] CreateAccountRequest $request, Request $httpRequest): JsonResponse
    {
        $ownerId = UserId::fromString($request->ownerId);
        $initialAmount = Money::fromString((string) $request->initialAmount);

        // Optional header: without it the behaviour is exactly the plain create
        if (!$httpRequest->headers->has(self::IDEMPOTENCY_HEADER)) {
            return self::created($this->accountService->createAccount($ownerId, $initialAmount), 201);
        }

        $key = trim((string) $httpRequest->headers->get(self::IDEMPOTENCY_HEADER));
        if ('' === $key || mb_strlen($key) > self::IDEMPOTENCY_KEY_MAX_LENGTH) {
            return new JsonResponse(
                ['error' => sprintf('%s must be 1-%d characters', self::IDEMPOTENCY_HEADER, self::IDEMPOTENCY_KEY_MAX_LENGTH)],
                400,
            );
        }

        $result = $this->accountService->createAccountIdempotently($key, $ownerId, $initialAmount);

        // Retry of a request that already created the account: same account, 200 instead of 201
        $response = self::created($result->accountId, $result->replayed ? 200 : 201);
        if ($result->replayed) {
            $response->headers->set('Idempotent-Replayed', 'true');
        }

        return $response;
    }

    private static function created(AccountId $accountId, int $status): JsonResponse
    {
        return new JsonResponse(
            ['id' => $accountId->toString()],
            $status,
            ['Location' => '/accounts/'.$accountId->toString()],
        );
    }

    #[Route('/accounts/{id}/deposit', name: 'account_deposit', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function deposit(string $id, #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] UpdateAccountRequest $request): JsonResponse
    {
        $this->accountService->depositToAccount(
            accountId: AccountId::fromString($id),
            amount: Money::fromString((string) $request->amount),
        );

        return new JsonResponse(null, 204);
    }

    #[Route('/accounts/{id}/withdraw', name: 'account_withdraw', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function withdraw(string $id, #[MapRequestPayload(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] UpdateAccountRequest $request): JsonResponse
    {
        $this->accountService->withdrawFromAccount(
            accountId: AccountId::fromString($id),
            amount: Money::fromString((string) $request->amount),
        );

        return new JsonResponse(null, 204);
    }

    #[Route('/accounts/{id}', name: 'account_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function show(string $id): JsonResponse
    {
        $accountView = $this->accountQueryService->getById(AccountId::fromString($id));

        return new JsonResponse([
            'id' => $accountView->accountId,
            'ownerId' => $accountView->ownerId,
            'balance' => (float) $accountView->balance,
            'createdDate' => $accountView->createdAt->format(\DATE_ATOM),
        ]);
    }

}
