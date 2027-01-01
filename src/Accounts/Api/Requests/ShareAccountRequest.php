<?php

namespace App\Accounts\Api\Requests;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ShareAccountRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $newOwnerId,
    ) {}

}
