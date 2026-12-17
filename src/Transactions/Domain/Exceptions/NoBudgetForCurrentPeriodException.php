<?php

declare(strict_types=1);

namespace App\Transactions\Domain\Exceptions;

use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Exception\DomainException;

/**
 * A transaction needs a budget for the current period. Its absence is a business-rule violation (422),
 * not a missing resource: the client addressed /transactions, not a budget (Lab 6 relaxes this rule).
 */
final class NoBudgetForCurrentPeriodException extends \DomainException implements DomainException
{
    public function __construct(Period $period)
    {
        parent::__construct(sprintf('No budget is defined for the current period %s', $period->toString()), 422);
    }

    public function errorCode(): string
    {
        return 'no-budget-for-period';
    }
}
