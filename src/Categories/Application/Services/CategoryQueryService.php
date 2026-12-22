<?php

namespace App\Categories\Application\Services;

use App\Categories\Application\Port\Out\CategoryView;
use App\Categories\Application\Port\Out\CategoryViews;

final class CategoryQueryService
{
    public function __construct(private CategoryViews $categoryViews)
    {
    }

    /** @return list<CategoryView> empty when there are no categories */
    public function all(): array
    {
        return $this->categoryViews->all();
    }
}
