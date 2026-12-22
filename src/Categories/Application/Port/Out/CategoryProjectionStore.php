<?php

namespace App\Categories\Application\Port\Out;

use App\Shared\Domain\ValueObjects\CategoryId;

interface CategoryProjectionStore
{
    public function insertNewRow(
        CategoryId $categoryId,
        string $name,
        int $sequenceNumber,
    ): void;

}
