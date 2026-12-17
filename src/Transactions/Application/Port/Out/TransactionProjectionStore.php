<?php

namespace App\Transactions\Application\Port\Out;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\Money;
use App\Transactions\Domain\ValueObjects\TransactionId;

interface TransactionProjectionStore
{
    public function upsert(
        TransactionId $transactionId,
        AccountId $accountId,
        Money $amount,
        ?string $reference,
        \DateTimeImmutable $occurredAt,
        int $sequenceNumber,
    ): void;

}
