<?php

declare(strict_types=1);

namespace App\Accounts\Application\Services;

use App\Accounts\Application\Exceptions\IdempotencyKeyInProgressException;
use App\Accounts\Application\Exceptions\IdempotencyKeyReusedException;
use App\Accounts\Application\Handlers\AccountsProjectionHandler;
use App\Accounts\Application\Port\Out\IdempotencyKeyStore;
use App\Accounts\Domain\Entities\Account;
use App\Accounts\Domain\Exceptions\AccountNotFoundException;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;

final class AccountService
{
    public function __construct(
        private AccountEventStoreRepositoryInterface $accountEventStoreRepository,
        private AccountsProjectionHandler $accountsProjectionHandler,
        private IdempotencyKeyStore $idempotencyKeyStore,
    )
    {
    }

    public function createAccount(UserId $ownerId, Money $initialAmount): AccountId
    {
        $account = Account::openAccount($ownerId, $initialAmount);
        $accountId = $account->getAccountId();
        $this->save($accountId, $account);

        return $accountId;
    }

    /**
     * createAccount guarded by a client-supplied Idempotency-Key: a retry with the same key and the same payload
     * returns the account the first request created instead of opening a second one.
     *
     * @throws IdempotencyKeyInProgressException the first request with this key has not finished yet
     * @throws IdempotencyKeyReusedException     the key was used before with a different owner or amount
     */
    public function createAccountIdempotently(string $idempotencyKey, UserId $ownerId, Money $initialAmount): CreateAccountResult
    {
        $requestHash = self::requestHash($ownerId, $initialAmount);

        // Claim the key BEFORE running the command: a look-up-then-insert would let two concurrent retries
        // both miss the key and both open an account
        if (!$this->idempotencyKeyStore->reserve($idempotencyKey, $requestHash)) {
            $record = $this->idempotencyKeyStore->find($idempotencyKey);

            // null: the owner of the reservation failed and released it just now
            if (null === $record || null === $record->accountId) {
                throw new IdempotencyKeyInProgressException();
            }
            if ($record->requestHash !== $requestHash) {
                throw new IdempotencyKeyReusedException();
            }

            return new CreateAccountResult($record->accountId, replayed: true);
        }

        try {
            $accountId = $this->createAccount($ownerId, $initialAmount);
        } catch (\Throwable $e) {
            $this->idempotencyKeyStore->release($idempotencyKey);

            throw $e;
        }

        $this->idempotencyKeyStore->complete($idempotencyKey, $accountId);

        return new CreateAccountResult($accountId, replayed: false);
    }

    public function depositToAccount(AccountId $accountId, Money $amount): void
    {
        $storedEvents = $this->accountEventStoreRepository->loadEvents($accountId);
        if ($storedEvents === []) {
            throw new AccountNotFoundException();
        }
        $account = Account::rehydrate($storedEvents);
        $account->deposit($amount);
        $this->save($accountId, $account);
    }

    public function withdrawFromAccount(AccountId $accountId, Money $amount): void
    {
        $storedEvents = $this->accountEventStoreRepository->loadEvents($accountId);
        if ($storedEvents === []) {
            throw new AccountNotFoundException();
        }
        $account = Account::rehydrate($storedEvents);
        $account->withdraw($amount);
        $this->save($accountId, $account);
    }

    // Event store first (source of truth), then the read model - synchronously, in event order
    private function save(AccountId $accountId, Account $account): void
    {
        $storedEvents = $this->accountEventStoreRepository->saveEvents(
            accountId: $accountId,
            newEvents: $account->getDomainEvents(),
            expectedVersion: $account->version()
        );
        $account->clearDomainEvents();

        foreach ($storedEvents as $storedEvent) {
            $this->accountsProjectionHandler->handle($storedEvent);
        }
    }

    // Identifies the payload, independent of its JSON formatting (key order, "100" vs "100.0")
    private static function requestHash(UserId $ownerId, Money $initialAmount): string
    {
        return hash('sha256', $ownerId->toString().'|'.number_format($initialAmount->amount(), 4, '.', ''));
    }
}
