<?php

namespace App\Categories\Application\Port\Out;

interface CategoryViews
{
    /** @return list<CategoryView> ordered by name */
    public function all(): array;
}
