<?php

namespace App\Accounts\Api\Requests;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateAccountRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $ownerId,

        // A decimal string ("100.50") keeps the exact value; a JSON number is still accepted
        #[Assert\Regex(pattern: '/^\d+(\.\d{1,4})?$/', message: 'Must be a non-negative amount with at most 4 decimal places.')]
        public string|int|float $initialAmount,
    ) {}

}
