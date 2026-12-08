<?php

namespace App\Accounts\Api\Requests;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateAccountRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $ownerId,

        #[Assert\PositiveOrZero]
        public float $initialAmount,
    ) {}

}
