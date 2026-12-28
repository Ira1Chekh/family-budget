<?php

namespace App\CategoryBudgets\Domain\Exceptions;

use App\Shared\Exception\DomainException;

class RefundExceedsSpendingException extends \DomainException implements DomainException
{
    public function __construct()
    {
        parent::__construct('Refund amount must not exceed the net spending of the period', 422);
    }

    public function errorCode(): string
    {
        return 'refund-exceeds-spending';
    }
}
