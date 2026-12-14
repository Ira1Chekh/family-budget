<?php

declare(strict_types=1);

namespace App\Accounts\Application\Exceptions;

use App\Shared\Exception\DomainException;

// The Idempotency-Key was already used for a request with a different payload
final class IdempotencyKeyReusedException extends \RuntimeException implements DomainException
{
    public function __construct()
    {
        parent::__construct('Idempotency-Key was already used with a different request', 422);
    }

    public function errorCode(): string
    {
        return 'idempotency-key-reused';
    }
}
