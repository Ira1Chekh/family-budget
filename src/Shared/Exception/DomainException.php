<?php

namespace App\Shared\Exception;

/**
 * Marks an exception as a client-facing business error. DomainExceptionListener turns it into
 * { "error": errorCode(), "message": getMessage() } with the HTTP status taken from getCode().
 */
interface DomainException extends \Throwable
{
    // Stable machine-readable code, e.g. "category-not-found"
    public function errorCode(): string;
}
