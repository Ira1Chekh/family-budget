<?php

declare(strict_types=1);

namespace App\Accounts\Application\Services;

use App\Accounts\Domain\ValueObjects\AccountId;

final readonly class CreateAccountResult
{
    public function __construct(
        public AccountId $accountId,
        // true when an earlier request with the same Idempotency-Key already created this account
        public bool $replayed,
    ) {
    }
}
