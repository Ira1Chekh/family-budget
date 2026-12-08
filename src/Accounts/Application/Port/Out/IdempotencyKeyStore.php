<?php

declare(strict_types=1);

namespace App\Accounts\Application\Port\Out;

use App\Accounts\Domain\ValueObjects\AccountId;

/**
 * Remembers which account an Idempotency-Key produced, so a retried "open account" command is not executed twice.
 * A key is reserved before the command runs and completed with the account id afterwards.
 */
interface IdempotencyKeyStore
{
    /**
     * Atomically claims the key. Exactly one of any number of concurrent callers gets true.
     */
    public function reserve(string $key, string $requestHash): bool;

    public function find(string $key): ?IdempotencyRecord;

    public function complete(string $key, AccountId $accountId): void;

    // Drops a reservation whose command failed, so the client can retry with the same key
    public function release(string $key): void;
}
