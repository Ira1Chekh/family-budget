<?php

declare(strict_types=1);

namespace App\Accounts\Application\Services;

use App\Accounts\Application\Exceptions\AccountAccessDeniedException;
use App\Accounts\Application\Exceptions\IdempotencyKeyInProgressException;
use App\Accounts\Application\Exceptions\IdempotencyKeyReusedException;
use App\Accounts\Application\Handlers\AccountsProjectionHandler;
use App\Accounts\Application\Port\Out\IdempotencyKeyStore;
use App\Accounts\Domain\Entities\Account;
use App\Accounts\Domain\Exceptions\AccountNotFoundException;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;

final class AccountService
{
    private const int MAX_SHARE_ATTEMPTS = 3;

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

    public function depositToAccount(AccountId $accountId, UserId $authId, Money $amount): void
    {
        $account = $this->getAccount($accountId);
        if (!$account->isOwnedBy($authId)) {
            throw new AccountAccessDeniedException();
        }
        $account->deposit($authId, $amount);
        $this->save($accountId, $account);
    }

    public function withdrawFromAccount(AccountId $accountId, UserId $authId, Money $amount): void
    {
        $account = $this->getAccount($accountId);
        if (!$account->isOwnedBy($authId)) {
            throw new AccountAccessDeniedException();
        }
        $account->withdraw($authId, $amount);
        $this->save($accountId, $account);
    }

    /**
     * On a stale write the whole share is repeated on the reloaded account, so a concurrent change is never lost
     * and the client does not have to repeat the request.
     *
     * @throws ConcurrencyConflictException when every attempt lost the race
     */
    public function shareAccount(AccountId $accountId, UserId $authId, UserId $newOwnerId): void
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->shareOnce($accountId, $authId, $newOwnerId);

                return;
            } catch (ConcurrencyConflictException $e) {
                if ($attempt >= self::MAX_SHARE_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    private function shareOnce(AccountId $accountId, UserId $authId, UserId $newOwnerId): void
    {
        $account = $this->getAccount($accountId);
        if (!$account->isOwnedBy($authId)) {
            throw new AccountAccessDeniedException();
        }
        $account->share($authId, $newOwnerId);
        $this->save($accountId, $account);
    }

    private function getAccount(AccountId $accountId): Account
    {
        $storedEvents = $this->accountEventStoreRepository->loadEvents($accountId);
        if ($storedEvents === []) {
            throw new AccountNotFoundException();
        }

        return Account::rehydrate($storedEvents);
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
        return hash('sha256', $ownerId->toString().'|'.$initialAmount->amount());
    }
}
