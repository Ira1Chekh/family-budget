<?php

namespace App\Categories\Domain\Repository;

use App\Shared\Domain\ValueObjects\CategoryId;

interface CategoryEventStoreRepositoryInterface
{
    public function saveEvents(CategoryId $categoryId, array $newEvents, int $expectedVersion): array;
    public function loadEvents(CategoryId $categoryId): array;

}
