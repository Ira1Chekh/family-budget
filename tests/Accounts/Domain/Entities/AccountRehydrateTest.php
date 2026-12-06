<?php

declare(strict_types=1);

namespace App\Tests\Accounts\Domain\Entities;

use App\Accounts\Domain\Entities\Account;
use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\MoneyDeposited;
use App\Accounts\Domain\Events\MoneyWithdrawn;
use App\Accounts\Domain\Exceptions\InsufficientFundsException;
use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use PHPUnit\Framework\TestCase;

final class AccountRehydrateTest extends TestCase
{
    private AccountId $accountId;
    private UserId $ownerId;
    private \DateTimeImmutable $at;

    protected function setUp(): void
    {
        $this->accountId = AccountId::generate();
        $this->ownerId = UserId::generate();
        $this->at = new \DateTimeImmutable('2026-04-01T10:00:00Z');
    }

    public function testRestoresStateAndVersionFromHistory(): void
    {
        $account = Account::rehydrate([
            new StoredEvent(new AccountOpened($this->accountId, $this->ownerId, Money::fromAmount(500.0), $this->at), 1, $this->at),
            new StoredEvent(new MoneyDeposited($this->accountId, $this->ownerId, Money::fromAmount(100.0), $this->at), 2, $this->at),
            new StoredEvent(new MoneyWithdrawn($this->accountId, $this->ownerId, Money::fromAmount(30.0), $this->at), 3, $this->at),
        ]);

        self::assertSame(3, $account->version());
        self::assertSame([], $account->getDomainEvents(), 'Replayed history must not be registered as new events');

        // Balance is 500 + 100 - 30 = 570: withdrawing a bit more is rejected, exactly 570 is allowed
        try {
            $account->withdraw(Money::fromAmount(570.01));
            self::fail('Expected insufficient funds');
        } catch (InsufficientFundsException) {
        }
        $account->withdraw(Money::fromAmount(570.0));

        $withdrawn = $account->getDomainEvents()[0];
        self::assertInstanceOf(MoneyWithdrawn::class, $withdrawn);
        self::assertSame($this->accountId->toString(), $withdrawn->accountId()->toString());
        self::assertSame($this->ownerId->toString(), $withdrawn->ownerId()->toString());
    }

    public function testVersionIsTheLastSequenceNumber(): void
    {
        $account = Account::rehydrate([
            new StoredEvent(new AccountOpened($this->accountId, $this->ownerId, Money::zero(), $this->at), 1, $this->at),
        ]);

        self::assertSame(1, $account->version());
    }

    public function testNewAccountHasVersionZero(): void
    {
        self::assertSame(0, Account::openAccount($this->ownerId, Money::zero())->version());
    }

    public function testRejectsEmptyHistory(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Account::rehydrate([]);
    }
}
