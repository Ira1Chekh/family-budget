<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Domain\ValueObjects;

use App\CategoryBudgets\Domain\Exceptions\InvalidPeriodException;

/**
 * A calendar year-month, e.g. 2026-05. Immutable, compared by value.
 */
final readonly class Period
{
    private const int MIN_YEAR = 1900;
    private const int MAX_YEAR = 9999;

    public function __construct(
        private int $year,
        private int $month,
    ) {
        if ($year < self::MIN_YEAR || $year > self::MAX_YEAR) {
            throw new InvalidPeriodException(sprintf('Year must be between %d and %d', self::MIN_YEAR, self::MAX_YEAR));
        }
        if ($month < 1 || $month > 12) {
            throw new InvalidPeriodException('Month must be between 1 and 12');
        }
    }

    /**
     * @param string $value "YYYY-MM", e.g. "2026-05"
     */
    public static function fromString(string $value): self
    {
        if (1 !== preg_match('/^(\d{4})-(\d{2})$/', $value, $matches)) {
            throw new InvalidPeriodException(sprintf('Invalid period "%s", expected YYYY-MM', $value));
        }

        return new self((int) $matches[1], (int) $matches[2]);
    }

    public function year(): int
    {
        return $this->year;
    }

    public function month(): int
    {
        return $this->month;
    }

    // "2026-05": zero-padded, so keys sort and compare correctly as strings
    public function toString(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }

    public function equals(self $other): bool
    {
        return $this->year === $other->year
            && $this->month === $other->month;
    }

    public function next(): self
    {
        if ($this->month < 12) {
            $nextMonth = $this->month + 1;

            return new self($this->year, $nextMonth);
        }

        $nextYear = $this->year + 1;

        return new self($nextYear, 1);
    }
}
