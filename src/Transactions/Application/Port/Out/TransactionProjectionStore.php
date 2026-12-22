<?php

namespace App\Transactions\Application\Port\Out;

use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Transactions\Domain\ValueObjects\TransactionId;

interface TransactionProjectionStore
{
    public function insert(
        TransactionId $transactionId,
        AccountId $accountId,
        CategoryId $categoryId,
        Money $amount,
        ?string $description,
        \DateTimeImmutable $occurredAt,
        int $sequenceNumber,
    ): void;

    // Removes every row; used only before a rebuild from the event stream
    public function clear(): void;

}
