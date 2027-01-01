<?php

declare(strict_types=1);

namespace App\Tests\Accounts\Domain;

use App\Accounts\Domain\Entities\Account;
use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\MoneyDeposited;
use App\Accounts\Domain\Events\MoneyWithdrawn;
use App\Accounts\Domain\Exceptions\InsufficientFundsException;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use PHPUnit\Framework\TestCase;

final class AccountTest extends TestCase
{
    public function testOpeningRaisesAccountOpened(): void
    {
        $account = Account::openAccount(UserId::generate(), Money::fromString('100'));

        $events = $account->getDomainEvents();
        self::assertCount(1, $events);
        self::assertInstanceOf(AccountOpened::class, $events[0]);
        self::assertSame('100.0000', $events[0]->initialAmount()->amount());
    }

    public function testDepositIncreasesBalance(): void
    {
        $ownerId = UserId::generate();
        $account = Account::openAccount($ownerId, Money::fromString('100'));

        $account->deposit($ownerId, Money::fromString('50'));

        self::assertSame('150.0000', $account->balance()->amount());
        $event = $account->getDomainEvents()[1];
        self::assertInstanceOf(MoneyDeposited::class, $event);
        self::assertSame('50.0000', $event->money()->amount());
    }

    public function testWithdrawWithinBalanceDecreasesIt(): void
    {
        $ownerId = UserId::generate();
        $account = Account::openAccount($ownerId, Money::fromString('100'));

        $account->withdraw($ownerId, Money::fromString('30'));

        self::assertSame('70.0000', $account->balance()->amount());
        $event = $account->getDomainEvents()[1];
        self::assertInstanceOf(MoneyWithdrawn::class, $event);
        self::assertSame('30.0000', $event->money()->amount());
    }

    public function testWithdrawMoreThanBalanceIsRejected(): void
    {
        $ownerId = UserId::generate();
        $account = Account::openAccount($ownerId, Money::fromString('100'));

        try {
            $account->withdraw($ownerId, Money::fromString('101'));
            self::fail('Expected InsufficientFundsException');
        } catch (InsufficientFundsException) {
        }

        self::assertCount(1, $account->getDomainEvents(), 'Only AccountOpened, no MoneyWithdrawn');
        self::assertSame('100.0000', $account->balance()->amount());
    }

    public function testWithdrawExactlyTheBalanceLeavesZero(): void
    {
        $ownerId = UserId::generate();
        $account = Account::openAccount($ownerId, Money::fromString('100'));

        $account->withdraw($ownerId, Money::fromString('100'));

        self::assertTrue($account->balance()->isZero());
        self::assertInstanceOf(MoneyWithdrawn::class, $account->getDomainEvents()[1]);
    }
}
