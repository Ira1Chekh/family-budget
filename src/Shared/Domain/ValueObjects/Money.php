<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObjects;

/**
 * Exact decimal money amount.
 *
 * PHP has no native decimal type, so the amount is kept as a normalized numeric string
 * ("150.5000") and all arithmetic goes through bcmath. The value never passes through a float,
 * so 0.10 + 0.20 is exactly 0.30.
 *
 * SCALE matches NUMERIC(20, 4) used by the projections. Input with more fractional digits
 * is rejected instead of silently rounded.
 */
final class Money
{
    public const int SCALE = 4;

    private const string FORMAT = '/^-?\d+(\.\d+)?$/';

    private function __construct(
        private readonly string $amount,
    ) {
    }

    public static function zero(): self
    {
        return new self(bcadd('0', '0', self::SCALE));
    }

    /**
     * @param string $amount plain decimal notation, e.g. "10", "10.5", "-3.1415"
     */
    public static function fromString(string $amount): self
    {
        if (1 !== preg_match(self::FORMAT, $amount)) {
            throw new \InvalidArgumentException(sprintf('Invalid money amount "%s"', $amount));
        }

        $dot = strpos($amount, '.');
        if (false !== $dot && strlen($amount) - $dot - 1 > self::SCALE) {
            throw new \InvalidArgumentException(sprintf(
                'Money amount "%s" has more than %d decimal places',
                $amount,
                self::SCALE,
            ));
        }

        return new self(bcadd($amount, '0', self::SCALE));
    }

    // Normalized fixed-point string with SCALE decimals, e.g. "150.5000"
    public function amount(): string
    {
        return $this->amount;
    }

    public function add(self $other): self
    {
        return new self(bcadd($this->amount, $other->amount, self::SCALE));
    }

    public function subtract(self $other): self
    {
        return new self(bcsub($this->amount, $other->amount, self::SCALE));
    }

    public function negate(): self
    {
        return self::zero()->subtract($this);
    }

    public function isZero(): bool
    {
        return 0 === $this->compareTo(self::zero());
    }

    public function isPositive(): bool
    {
        return $this->compareTo(self::zero()) > 0;
    }

    public function isNegative(): bool
    {
        return $this->compareTo(self::zero()) < 0;
    }

    public function isGreaterThan(self $other): bool
    {
        return $this->compareTo($other) > 0;
    }

    public function isLessThan(self $other): bool
    {
        return $this->compareTo($other) < 0;
    }

    public function equals(self $other): bool
    {
        return 0 === $this->compareTo($other);
    }

    private function compareTo(self $other): int
    {
        return bccomp($this->amount, $other->amount, self::SCALE);
    }
}
