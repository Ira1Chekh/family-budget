<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Application\Services;

use App\CategoryBudgets\Domain\ValueObjects\Period;

/**
 * Outcome of closing a period, as told to the caller.
 */
final readonly class ClosePeriodResult
{
    /**
     * @param list<string>          $closed        category ids closed by this run
     * @param array<string, string> $rolledOver    category id => carried-over amount (decimal string); a subset of $closed
     * @param list<string>          $alreadyClosed category ids closed by an earlier run and skipped by this one
     */
    public function __construct(
        public Period $period,
        public Period $nextPeriod,
        public array $closed = [],
        public array $rolledOver = [],
        public array $alreadyClosed = [],
    ) {
    }

    public function outcome(): string
    {
        return match (true) {
            [] !== $this->closed => 'closed',
            [] !== $this->alreadyClosed => 'already closed',
            default => 'nothing to close',
        };
    }
}
