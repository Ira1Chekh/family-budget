<?php

declare(strict_types=1);

namespace App\Tests\Accounts\Domain;

use App\Accounts\Domain\Entities\Account;
use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\MoneyDeposited;
use App\Accounts\Domain\Events\MoneyWithdrawn;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use PHPUnit\Framework\TestCase;

final class AccountReplayTest extends TestCase
{
    public function testRehydratingProducesTheSameBalance(): void
    {
        $id = AccountId::generate();
        $owner = UserId::generate();
        $at = new \DateTimeImmutable();

        $account = Account::rehydrate([
            new StoredEvent(new AccountOpened($id, $owner, Money::fromString('100'), $at), 1, $at),
            new StoredEvent(new MoneyDeposited($id, $owner, Money::fromString('50'), $at), 2, $at),
            new StoredEvent(new MoneyWithdrawn($id, $owner, Money::fromString('30'), $at), 3, $at),
        ]);

        self::assertSame('120.0000', $account->balance()->amount());
    }
}
