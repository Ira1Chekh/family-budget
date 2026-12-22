<?php

namespace App\Transactions\Application\Services;

use App\Shared\Domain\ValueObjects\Money;
use App\Transactions\Domain\ValueObjects\TransactionId;

final readonly class RecordTransactionResult
{
    public function __construct(
        public TransactionId $transactionId,
        public Money $accountBalance,
        // null when no budget is defined for the category in the current period
        public ?Money $budgetSpent,
    ) {}

}
