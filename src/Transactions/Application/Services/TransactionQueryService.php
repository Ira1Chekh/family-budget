<?php

declare(strict_types=1);

namespace App\Transactions\Application\Services;

use App\Accounts\Application\Port\Out\AccountViews;
use App\Accounts\Domain\Exceptions\AccountNotFoundException;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Transactions\Application\Port\Out\TransactionView;
use App\Transactions\Application\Port\Out\TransactionViews;

final class TransactionQueryService
{
    public function __construct(
        private TransactionViews $transactionViews,
        private AccountViews $accountViews,
    ) {
    }

    /**
     * @return list<TransactionView> newest first; empty when the account has no transactions
     *
     * @throws AccountNotFoundException
     */
    public function getListByAccountId(AccountId $accountId): array
    {
        if (null === $this->accountViews->findById($accountId)) {
            throw new AccountNotFoundException();
        }

        return $this->transactionViews->getListByAccountId($accountId);
    }
}
