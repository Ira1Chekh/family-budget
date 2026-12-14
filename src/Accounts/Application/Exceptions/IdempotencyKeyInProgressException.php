<?php

declare(strict_types=1);

namespace App\Accounts\Application\Exceptions;

use App\Shared\Exception\DomainException;

// Another request with the same Idempotency-Key has not finished yet; the client should retry a bit later
final class IdempotencyKeyInProgressException extends \RuntimeException implements DomainException
{
    public function __construct()
    {
        parent::__construct('A request with this Idempotency-Key is still in progress', 409);
    }

    public function errorCode(): string
    {
        return 'idempotency-key-in-progress';
    }
}
