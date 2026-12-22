<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObjects;

use Symfony\Component\Uid\Uuid;

final class AccountId
{
    private function __construct(
        private readonly string $value,
    ) {
    }

    public static function generate(): self
    {
        return new self(Uuid::v4()->toRfc4122());
    }

    public static function fromString(string $value): self
    {
        if (!Uuid::isValid($value)) {
            throw new \InvalidArgumentException(sprintf('Invalid account id "%s"', $value));
        }

        // Lower case is canonical: MongoDB compares ids as plain strings
        return new self(strtolower($value));
    }

    public function toString(): string
    {
        return $this->value;
    }
}
