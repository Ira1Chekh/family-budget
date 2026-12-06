<?php

declare(strict_types=1);

namespace App\Accounts\Application\Services;

use App\Accounts\Domain\Entities\Account;
use App\Accounts\Domain\Exceptions\AccountNotFoundException;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;

final class AccountService
{
    public function __construct(
        private AccountEventStoreRepositoryInterface $accountEventStoreRepository
    )
    {
    }

    public function createAccount(UserId $ownerId, Money $initialAmount): AccountId
    {
        $account = Account::openAccount($ownerId, $initialAmount);
        $accountId = $account->getAccountId();
        $this->accountEventStoreRepository->saveEvents(
            accountId: $accountId,
            newEvents: $account->getDomainEvents(),
            expectedVersion: $account->version()
        );
        $account->clearDomainEvents();

        return $accountId;
    }

    public function depositToAccount(AccountId $accountId, Money $amount): void
    {
        $storedEvents = $this->accountEventStoreRepository->loadEvents($accountId);
        if ($storedEvents === []) {
            throw new AccountNotFoundException();
        }
        $account = Account::rehydrate($storedEvents);
        $account->deposit($amount);
        $this->accountEventStoreRepository->saveEvents(
            accountId: $accountId,
            newEvents: $account->getDomainEvents(),
            expectedVersion: $account->version()
        );
        $account->clearDomainEvents();
    }

    public function withdrawFromAccount(AccountId $accountId, Money $amount): void
    {
        $storedEvents = $this->accountEventStoreRepository->loadEvents($accountId);
        if ($storedEvents === []) {
            throw new AccountNotFoundException();
        }
        $account = Account::rehydrate($storedEvents);
        $account->withdraw($amount);
        $this->accountEventStoreRepository->saveEvents(
            accountId: $accountId,
            newEvents: $account->getDomainEvents(),
            expectedVersion: $account->version()
        );
        $account->clearDomainEvents();
    }

}
