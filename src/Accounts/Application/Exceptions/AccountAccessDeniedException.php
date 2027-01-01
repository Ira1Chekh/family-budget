<?php

namespace App\Accounts\Application\Exceptions;

use App\Shared\Exception\DomainException;

class AccountAccessDeniedException extends \RuntimeException implements DomainException
{
    public function __construct()
    {
        parent::__construct('Account access denied', 403);
    }

    public function errorCode(): string
    {
        return 'account-access-denied';
    }
}
