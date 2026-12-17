<?php

declare(strict_types=1);

namespace App\Transactions\Application\Exceptions;

use App\Shared\Exception\DomainException;

/**
 * The budget write failed after the withdrawal was stored, and the withdrawal was reversed with
 * WithdrawalCompensated. Nothing changed for the client, but the request did not go through: 503, retry later.
 */
final class TransactionCompensatedException extends \RuntimeException implements DomainException
{
    public function __construct(\Throwable $previous)
    {
        parent::__construct(
            'The budget could not be updated, so the withdrawal was reversed and no transaction was recorded. Please retry later.',
            503,
            $previous,
        );
    }

    public function errorCode(): string
    {
        return 'transaction-compensated';
    }
}
