<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObjects;

final class Money
{
    private function __construct(
        private readonly float $amount,
    ) {
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public static function fromAmount(float $amount): self
    {
        return new self($amount);
    }

    public function amount(): float
    {
        return $this->amount;
    }

    public function add(self $other): self
    {
        return new self($this->amount + $other->amount);
    }

    public function subtract(self $other): self
    {
        return new self($this->amount - $other->amount);
    }

    public function isZero(): bool
    {
        return $this->amount == 0;
    }

    public function isPositive(): bool
    {
        return $this->amount > 0;
    }

    public function isNegative(): bool
    {
        return $this->amount < 0;
    }

    public function isGreaterThan(self $other): bool
    {
        return $this->amount > $other->amount;
    }

    public function isLessThan(self $other): bool
    {
        return $this->amount < $other->amount;
    }

    public function equals(self $other): bool
    {
        return $this->amount === $other->amount;
    }
}
