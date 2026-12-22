<?php

declare(strict_types=1);

namespace App\Categories\Application\Port\Out;

use App\Categories\Application\Exceptions\CategoryNameAlreadyExistsException;

// Write-side name reservation backed by a unique key; never used for reads
interface CategoryNameIndex
{
    /** @throws CategoryNameAlreadyExistsException */
    public function insert(string $canonicalName): void;
}
