<?php

declare(strict_types=1);

namespace App\Transactions\Application\Exceptions;

use App\Shared\Exception\DomainException;

final class TransactionNotFoundException extends \DomainException implements DomainException
{
    public function __construct()
    {
        parent::__construct('Transaction not found', 404);
    }

    public function errorCode(): string
    {
        return 'transaction-not-found';
    }
}
