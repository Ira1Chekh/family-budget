<?php

declare(strict_types=1);

namespace App\Accounts\Application\Port\Out;

/**
 * One row of the accounts read model, as returned by AccountViews.
 * Balance is a decimal string (exact, as stored in NUMERIC), not a float.
 */
final readonly class AccountView
{
    public function __construct(
        public string $accountId,
        public string $ownerId,
        public string $balance,
        public \DateTimeImmutable $createdAt,
        // Sequence number of the last event applied to this row
        public int $version,
    ) {
    }
}
