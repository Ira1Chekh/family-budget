<?php

namespace App\Shared\Domain\Entities;

use App\Shared\Domain\ValueObjects\UserId;

class User
{
    public function __construct(
        private UserId $userId,
        private ?string $name = null,
    ){}

    public function getId(): UserId
    {
        return $this->userId;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

}
