<?php

declare(strict_types=1);

namespace App\Categories\Application\Port\Out;

final readonly class CategoryView
{
    public function __construct(
        public string $categoryId,
        public string $name,
    ){}
}
