<?php

namespace App\Categories\Domain\Exceptions;

use App\Shared\Exception\DomainException;

final class CategoryNotFoundException extends \DomainException implements DomainException
{
    public function __construct()
    {
        parent::__construct('Category not found', 404);
    }

    public function errorCode(): string
    {
        return 'category-not-found';
    }
}
