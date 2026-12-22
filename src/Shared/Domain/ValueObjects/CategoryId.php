<?php

declare(strict_types=1);

namespace App\Shared\Domain\ValueObjects;

class CategoryId extends AbstractUuid
{
    // Well-known id of the system "Uncategorized" category: the same on every environment,
    // so legacy budget events without a category can be routed to it when they are read (upcasting)
    public const string UNCATEGORIZED = '00000000-0000-4000-8000-000000000000';

    public static function uncategorized(): static
    {
        return static::fromString(self::UNCATEGORIZED);
    }

    public function isUncategorized(): bool
    {
        return self::UNCATEGORIZED === $this->toString();
    }
}
