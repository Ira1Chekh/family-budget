<?php

declare(strict_types=1);

namespace App\Accounts\Application\Services;

use App\Accounts\Application\Port\Out\AccountView;
use App\Accounts\Application\Port\Out\AccountViews;
use App\Accounts\Domain\Exceptions\AccountNotFoundException;
use App\Accounts\Domain\ValueObjects\AccountId;

final class AccountQueryService
{
    public function __construct(private AccountViews $accountViews)
    {}

    public function getById(AccountId $accountId): AccountView
    {
        $account = $this->accountViews->findById(accountId: $accountId);

        if (null === $account) {
            throw new AccountNotFoundException();
        }

        return $account;
    }
}
