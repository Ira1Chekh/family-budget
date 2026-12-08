<?php

namespace App\Accounts\Api\Requests;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class UpdateAccountRequest
{
    public function __construct(
        #[Assert\Positive]
        public float $amount,
    ) {}

}
