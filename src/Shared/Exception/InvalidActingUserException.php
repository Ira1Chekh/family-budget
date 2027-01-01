<?php

namespace App\Shared\Exception;

final class InvalidActingUserException extends \RuntimeException implements DomainException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 400);
    }

    public function errorCode(): string
    {
        return 'invalid-acting-user';
    }
}
