<?php

declare(strict_types=1);

namespace App\Budgets\Domain\Exceptions;

use App\Shared\Exception\DomainException;

final class BudgetNotFoundException extends \DomainException implements DomainException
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
