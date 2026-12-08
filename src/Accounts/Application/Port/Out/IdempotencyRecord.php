<?php

declare(strict_types=1);

namespace App\Accounts\Application\Port\Out;

use App\Accounts\Domain\ValueObjects\AccountId;

final readonly class IdempotencyRecord
{
    public function __construct(
        public string $requestHash,
        // null while the first request with this key is still running
        public ?AccountId $accountId,
    ) {
    }
}
