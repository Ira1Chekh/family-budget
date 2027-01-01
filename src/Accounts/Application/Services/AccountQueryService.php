<?php

declare(strict_types=1);

namespace App\Accounts\Application\Services;

use App\Accounts\Application\Port\Out\AccountView;
use App\Accounts\Application\Port\Out\AccountViews;
use App\Accounts\Domain\Exceptions\AccountNotFoundException;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\UserId;

final class AccountQueryService
{
    public function __construct(private AccountViews $accountViews)
    {}

    public function getAccount(AccountId $accountId, UserId $authId): AccountView
    {
        $account = $this->accountViews->findById(accountId: $accountId);

        if (null === $account || !in_array($authId->toString(), $account->ownerIds, true)) {
            throw new AccountNotFoundException();
        }

        return $account;
    }

    /**
     * @return list<AccountView> oldest account first
     */
    public function listAccountsForUser(UserId $authId): array
    {
        return $this->accountViews->findByOwner($authId);
    }
}
