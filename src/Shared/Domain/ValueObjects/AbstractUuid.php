<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObjects;

use Symfony\Component\Uid\Uuid;

abstract class AbstractUuid
{
    final private function __construct(
        private readonly string $value
    ) {
    }

    public static function generate(): static
    {
        return new static(Uuid::v4()->toRfc4122());
    }

    public static function fromString(string $value): static
    {
        if (!Uuid::isValid($value)) {
            throw new \InvalidArgumentException(sprintf('Invalid id "%s"', $value));
        }

        // Lower case is canonical: MongoDB compares ids as plain strings
        return new static(strtolower($value));
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return static::class === $other::class && $this->value === $other->value;
    }
}
