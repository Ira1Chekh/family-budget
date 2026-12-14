<?php

namespace App\Accounts\Domain\Exceptions;

use App\Shared\Exception\DomainException;

final class AccountNotFoundException extends \DomainException implements DomainException
{
    public function __construct()
    {
        parent::__construct('Account not found', 404);
    }

    public function errorCode(): string
    {
        return 'account-not-found';
    }
}
