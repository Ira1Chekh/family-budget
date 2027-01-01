<?php

declare(strict_types=1);

namespace App\Accounts\Domain\Entities;

use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\AccountShared;
use App\Accounts\Domain\Events\MoneyDeposited;
use App\Accounts\Domain\Events\MoneyWithdrawn;
use App\Accounts\Domain\Events\RefundCredited;
use App\Accounts\Domain\Events\WithdrawalCompensated;
use App\Accounts\Domain\Exceptions\InsufficientFundsException;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Aggregate\AggregateRoot;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use DateTimeImmutable;

final class Account extends AggregateRoot
{
    private AccountId $accountId;
    /** @var array<string, UserId> */
    private array $owners = [];
    private Money $balance;
    private int $version = 0;

    private function __construct()
    {
    }

    public function getAccountId(): AccountId
    {
        return $this->accountId;
    }

    public function balance(): Money
    {
        return $this->balance;
    }

    public static function openAccount(UserId $ownerId, Money $initialAmount): self
    {
        if ($initialAmount->isNegative()) {
            throw new \DomainException('Initial amount must not be negative');
        }

        $account = new self();

        $event = new AccountOpened(
            accountId: AccountId::generate(),
            ownerId: $ownerId,
            initialAmount: $initialAmount,
            occurredAt: new DateTimeImmutable(),
        );
        $account->apply($event);
        $account->registerEvent($event);

        return $account;
    }

    public function deposit(UserId $ownerId, Money $amount): void
    {
        if (!$amount->isPositive()) {
            throw new \DomainException('Deposit must be positive');
        }

        $event = new MoneyDeposited(
            accountId: $this->accountId,
            ownerId: $ownerId,
            amount: $amount,
            occurredAt: new DateTimeImmutable()
        );
        $this->apply($event);
        $this->registerEvent($event);
    }

    public function withdraw(UserId $ownerId, Money $amount, ?DateTimeImmutable $occurredAt = null): void
    {
        if (!$amount->isPositive()) {
            throw new \DomainException('Withdraw amount must be positive');
        }
        if ($amount->isGreaterThan($this->balance)) {
            throw new InsufficientFundsException();
        }

        $event = new MoneyWithdrawn(
            accountId: $this->accountId,
            ownerId: $ownerId,
            amount: $amount,
            occurredAt: $occurredAt ?? new DateTimeImmutable()
        );
        $this->apply($event);
        $this->registerEvent($event);
    }

    public function compensateWithdrawal(UserId $ownerId, Money $amount, ?DateTimeImmutable $occurredAt = null): void
    {
        if (!$amount->isPositive()) {
            throw new \DomainException('Compensate amount must be positive');
        }

        $event = new WithdrawalCompensated(
            accountId: $this->accountId,
            ownerId: $ownerId,
            amount: $amount,
            occurredAt: $occurredAt ?? new DateTimeImmutable()
        );
        $this->apply($event);
        $this->registerEvent($event);
    }

    public function refund(UserId $ownerId, Money $amount, DateTimeImmutable $occurredAt): void
    {
        if (!$amount->isPositive()) {
            throw new \DomainException('Refund amount must be positive');
        }
        $event = new RefundCredited(
            accountId: $this->accountId,
            ownerId: $ownerId,
            amount: $amount,
            occurredAt: $occurredAt
        );
        $this->apply($event);
        $this->registerEvent($event);
    }

    public function share(UserId $ownerId, UserId $newOwnerId): void
    {
        if ($this->isOwnedBy($newOwnerId)) {
            return;
        }

        $event = new AccountShared(
            accountId: $this->accountId,
            ownerId: $ownerId,
            newOwnerId: $newOwnerId,
            occurredAt: new DateTimeImmutable()
        );
        $this->apply($event);
        $this->registerEvent($event);
    }

    public function isOwnedBy(UserId $userId): bool
    {
        return isset($this->owners[$userId->toString()]);
    }


    private function apply(DomainEvent $event): void
    {
        match (true) {
            $event instanceof AccountOpened => $this->applyAccountOpened($event),
            $event instanceof MoneyDeposited => $this->balance = $this->balance->add($event->money()),
            $event instanceof MoneyWithdrawn => $this->balance = $this->balance->subtract($event->money()),
            $event instanceof WithdrawalCompensated => $this->balance = $this->balance->add($event->money()),
            $event instanceof RefundCredited => $this->balance = $this->balance->add($event->money()),
            $event instanceof AccountShared => $this->owners[$event->newOwnerId()->toString()] = $event->newOwnerId(),
            default => throw new \LogicException(sprintf('Account cannot apply unknown event %s', $event::class)),
        };
    }

    private function applyAccountOpened(AccountOpened $event): void
    {
        $this->accountId = $event->accountId();
        $this->owners[$event->ownerId()->toString()] = $event->ownerId();
        $this->balance = $event->initialAmount();
    }

    /**
     * @param list<StoredEvent> $storedEvents
     */
    public static function rehydrate(array $storedEvents): self
    {
        if ([] === $storedEvents) {
            throw new \InvalidArgumentException('Cannot rehydrate an Account without events');
        }

        $account = new self();

        foreach ($storedEvents as $storedEvent) {
            $account->apply($storedEvent->event());
            $account->version = $storedEvent->sequenceNumber();
        }

        return $account;
    }

    // Sequence number of the last stored event this Account was loaded from (0 for a new, unsaved account).
    public function version(): int
    {
        return $this->version;
    }
}
