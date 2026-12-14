<?php

declare(strict_types=1);

namespace App\Accounts\Domain\Exceptions;

use App\Shared\Exception\DomainException;

final class InsufficientFundsException extends \DomainException implements DomainException
{
    public function __construct()
    {
        parent::__construct('Insufficient funds', 422);
    }

    public function errorCode(): string
    {
        return 'insufficient-funds';
    }
}
