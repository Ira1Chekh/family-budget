<?php

namespace App\Categories\Application\Command;

final readonly class CreateCategoryCommand
{
    public function __construct(private string $name) {
    }

    public function name(): string
    {
        return $this->name;
    }

}
