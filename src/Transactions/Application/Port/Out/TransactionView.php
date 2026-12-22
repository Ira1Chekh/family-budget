<?php

namespace App\Transactions\Application\Port\Out;

final readonly class TransactionView
{
    public function __construct(
        public string $transactionId,
        public string $accountId,
        public string $categoryId,
        // null when the category is missing from the categories read model
        public ?string $categoryName,
        public string $amount,
        public ?string $description,
        public \DateTimeImmutable $occurredAt,
        public int $version,
    )
    {}

}
