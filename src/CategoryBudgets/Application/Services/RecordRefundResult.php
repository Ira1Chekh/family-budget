<?php

namespace App\CategoryBudgets\Application\Services;

use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\TransactionId;

final readonly class RecordRefundResult
{
    public function __construct(
        public TransactionId $transactionId,
        public AccountId $accountId,
        public CategoryId $categoryId,
        public Period $period,
    ) {
    }
}
