<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Domain\Exceptions;

use App\Shared\Exception\DomainException;

// Still an \InvalidArgumentException for the domain; for the API it is a client error answered with 400
final class InvalidPeriodException extends \InvalidArgumentException implements DomainException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 400);
    }

    public function errorCode(): string
    {
        return 'invalid-period';
    }
}
