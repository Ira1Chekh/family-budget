<?php

declare(strict_types=1);

namespace App\Accounts\Application\Port\Out;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\UserId;

/**
 * Read side of the accounts read model (CQRS query port). Reads the projection only, never the event store.
 */
interface AccountViews
{
    public function findById(AccountId $accountId): ?AccountView;

    /**
     * @return list<AccountView> oldest account first
     */
    public function findByOwner(UserId $ownerId): array;
}
