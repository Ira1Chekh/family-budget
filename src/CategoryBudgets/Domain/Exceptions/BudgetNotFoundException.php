<?php

namespace App\CategoryBudgets\Domain\Exceptions;

use App\Shared\Exception\DomainException;

class BudgetNotFoundException extends \DomainException implements DomainException
{
    public function __construct()
    {
        parent::__construct('Budget not found', 404);
    }

    public function errorCode(): string
    {
        return 'budget-not-found';
    }
}
