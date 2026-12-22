<?php

declare(strict_types=1);

namespace App\Categories\Application\Exceptions;

use App\Shared\Exception\DomainException;

final class CategoryNameAlreadyExistsException extends \RuntimeException implements DomainException
{
    public function __construct(string $name)
    {
        parent::__construct(sprintf('Category "%s" already exists', $name), 409);
    }

    public function errorCode(): string
    {
        return 'category-name-already-exists';
    }
}
