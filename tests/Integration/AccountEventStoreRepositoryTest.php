<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Accounts\Application\Port\Out\AccountViews;
use App\Accounts\Application\Services\AccountService;
use App\Accounts\Domain\Entities\Account;
use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\MoneyDeposited;
use App\Accounts\Domain\Events\MoneyWithdrawn;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs against the real MongoDB configured through MONGO_URI.
 * Use bin/integration-tests.sh to run it against a throwaway MongoDB container.
 */
#[Group('integration')]
final class AccountEventStoreRepositoryTest extends KernelTestCase
{
    private AccountEventStoreRepositoryInterface $repository;

    protected function setUp(): void
    {
        $this->repository = self::getContainer()->get(AccountEventStoreRepositoryInterface::class);
    }

    // Full path: real AccountService + real event store + real MongoDB
    public function testServiceOpenDepositWithdrawIsStoredAndReplayed(): void
    {
        $service = self::getContainer()->get(AccountService::class);

        $ownerId = UserId::generate();
        $accountId = $service->createAccount($ownerId, Money::fromString('100'));
        $service->depositToAccount($accountId, $ownerId, Money::fromString('50'));
        $service->withdrawFromAccount($accountId, $ownerId, Money::fromString('30'));

        $events = $this->repository->loadEvents($accountId);

        self::assertCount(3, $events);
        self::assertSame([1, 2, 3], array_map(static fn (StoredEvent $e) => $e->sequenceNumber(), $events));
        self::assertInstanceOf(AccountOpened::class, $events[0]->event());
        self::assertInstanceOf(MoneyDeposited::class, $events[1]->event());
        self::assertInstanceOf(MoneyWithdrawn::class, $events[2]->event());

        self::assertSame('120.0000', Account::rehydrate($events)->balance()->amount());

        // Read model in PostgreSQL is updated synchronously by the same calls
        $view = self::getContainer()->get(AccountViews::class)->findById($accountId);
        self::assertNotNull($view);
        self::assertSame('120.0000', $view->balance);
        self::assertSame(3, $view->version);
        self::assertSame([$ownerId->toString()], $view->ownerIds);
        self::assertSame([$accountId->toString()], array_map(
            static fn ($v) => $v->accountId,
            self::getContainer()->get(AccountViews::class)->findByOwner($ownerId),
        ));
    }

    public function testSavesAndLoadsEventsInOrder(): void
    {
        $ownerId = UserId::generate();
        $account = Account::openAccount($ownerId, Money::fromString('500'));
        $account->deposit($ownerId, Money::fromString('100'));
        $account->withdraw($ownerId, Money::fromString('30'));
        $accountId = $this->accountIdOf($account);

        $saved = $this->repository->saveEvents($accountId, $account->getDomainEvents(), 0);

        self::assertSame([1, 2, 3], array_map(static fn (StoredEvent $e) => $e->sequenceNumber(), $saved));

        $loaded = $this->repository->loadEvents($accountId);

        self::assertSame([1, 2, 3], array_map(static fn (StoredEvent $e) => $e->sequenceNumber(), $loaded));

        $opened = $loaded[0]->event();
        self::assertInstanceOf(AccountOpened::class, $opened);
        self::assertSame($accountId->toString(), $opened->accountId()->toString());
        self::assertSame($ownerId->toString(), $opened->ownerId()->toString());
        self::assertSame('500.0000', $opened->initialAmount()->amount());

        self::assertInstanceOf(MoneyDeposited::class, $loaded[1]->event());
        self::assertSame('100.0000', $loaded[1]->event()->money()->amount());

        self::assertInstanceOf(MoneyWithdrawn::class, $loaded[2]->event());
        self::assertSame('30.0000', $loaded[2]->event()->money()->amount());

        foreach ($loaded as $stored) {
            self::assertSame($accountId->toString(), $stored->event()->accountId()->toString());
        }

        // BSON keeps milliseconds only
        self::assertSame(
            $saved[0]->occurredAt()->format('Y-m-d\TH:i:s.v'),
            $loaded[0]->occurredAt()->format('Y-m-d\TH:i:s.v'),
        );
    }

    public function testContinuesNumberingFromExpectedVersion(): void
    {
        $ownerId = UserId::generate();
        $account = Account::openAccount($ownerId, Money::fromString('10'));
        $accountId = $this->accountIdOf($account);
        $this->repository->saveEvents($accountId, $account->getDomainEvents(), 0);
        $account->clearDomainEvents();

        $account->deposit($ownerId, Money::fromString('5'));
        $account->deposit($ownerId, Money::fromString('7'));
        $saved = $this->repository->saveEvents($accountId, $account->getDomainEvents(), 1);

        self::assertSame([2, 3], array_map(static fn (StoredEvent $e) => $e->sequenceNumber(), $saved));
        self::assertCount(3, $this->repository->loadEvents($accountId));
    }

    public function testRejectsAppendWithStaleExpectedVersion(): void
    {
        $ownerId = UserId::generate();
        $account = Account::openAccount($ownerId, Money::fromString('10'));
        $accountId = $this->accountIdOf($account);
        $this->repository->saveEvents($accountId, $account->getDomainEvents(), 0);
        $account->clearDomainEvents();

        $account->deposit($ownerId, Money::fromString('5'));

        try {
            // Version 0 is stale: sequence number 1 is already taken
            $this->repository->saveEvents($accountId, $account->getDomainEvents(), 0);
            self::fail('Expected the duplicate sequence number to be rejected');
        } catch (ConcurrencyConflictException) {
        }

        $loaded = $this->repository->loadEvents($accountId);
        self::assertCount(1, $loaded);
        self::assertInstanceOf(AccountOpened::class, $loaded[0]->event());
    }

    public function testRejectsAppendWithExpectedVersionAheadOfStream(): void
    {
        $ownerId = UserId::generate();
        $account = Account::openAccount($ownerId, Money::fromString('10'));
        $accountId = $this->accountIdOf($account);
        $this->repository->saveEvents($accountId, $account->getDomainEvents(), 0);
        $account->clearDomainEvents();

        $account->deposit($ownerId, Money::fromString('5'));

        try {
            // Stream is at version 1; appending at 5 would leave a gap in the sequence
            $this->repository->saveEvents($accountId, $account->getDomainEvents(), 5);
            self::fail('Expected a concurrency conflict');
        } catch (ConcurrencyConflictException) {
        }

        self::assertCount(1, $this->repository->loadEvents($accountId));
    }

    public function testRejectsSecondOpeningOfTheSameStream(): void
    {
        $account = Account::openAccount(UserId::generate(), Money::fromString('10'));
        $accountId = $this->accountIdOf($account);
        $this->repository->saveEvents($accountId, $account->getDomainEvents(), 0);

        $this->expectException(ConcurrencyConflictException::class);

        $this->repository->saveEvents($accountId, $account->getDomainEvents(), 0);
    }

    public function testLoadsNothingForUnknownAccount(): void
    {
        self::assertSame([], $this->repository->loadEvents(AccountId::generate()));
    }

    private function accountIdOf(Account $account): AccountId
    {
        $opened = $account->getDomainEvents()[0];
        self::assertInstanceOf(AccountOpened::class, $opened);

        return $opened->accountId();
    }
}
