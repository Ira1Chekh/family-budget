<?php

namespace App\Transactions\Application\Port\Out;

use App\Shared\Domain\ValueObjects\AccountId;

interface TransactionViews
{
    /** @return list<TransactionView> newest first */
    public function getListByAccountId(AccountId $accountId): array;
}
