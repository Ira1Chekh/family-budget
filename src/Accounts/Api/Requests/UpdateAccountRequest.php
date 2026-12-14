<?php

namespace App\Accounts\Api\Requests;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateAccountRequest
{
    public function __construct(
        // A decimal string ("10.50") keeps the exact value; a JSON number is still accepted
        #[Assert\Regex(pattern: '/^\d+(\.\d{1,4})?$/', message: 'Must be a non-negative amount with at most 4 decimal places.')]
        #[Assert\Positive]
        public string|int|float $amount,
    ) {}

}
