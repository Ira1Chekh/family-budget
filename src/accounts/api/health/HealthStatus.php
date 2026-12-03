<?php

declare(strict_types=1);

namespace App\accounts\api\health;

/**
 * HTTP response DTO for the health endpoint (not a domain object).
 */
final readonly class HealthStatus
{
    public const string UP = 'UP';

    public function __construct(
        public string $status,
    ) {
    }

    public static function up(): self
    {
        return new self(self::UP);
    }
}
