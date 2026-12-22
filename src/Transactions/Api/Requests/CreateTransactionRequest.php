<?php

namespace App\Transactions\Api\Requests;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateTransactionRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $accountId,

        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $categoryId,

        // A decimal string ("50.00") keeps the exact value; a JSON number is still accepted
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/^\d+(\.\d{1,4})?$/', message: 'Must be a positive amount with at most 4 decimal places.')]
        #[Assert\Positive]
        public string|int|float $amount,

        #[Assert\Length(max: 255)]
        public ?string $description = null,
    ) {}

}
