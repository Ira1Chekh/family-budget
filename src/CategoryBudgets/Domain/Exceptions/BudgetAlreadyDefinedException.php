<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Domain\Exceptions;

use App\Shared\Exception\DomainException;

final class BudgetAlreadyDefinedException extends \DomainException implements DomainException
{
    public function __construct()
    {
        parent::__construct('Budget already defined for this category and period', 409);
    }

    public function errorCode(): string
    {
        return 'budget-already-defined';
    }
}
