<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure\Persistence\Repository;

use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\AccountShared;
use App\Accounts\Domain\Events\MoneyDeposited;
use App\Accounts\Domain\Events\MoneyWithdrawn;
use App\Accounts\Domain\Events\RefundCredited;
use App\Accounts\Domain\Events\WithdrawalCompensated;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use Doctrine\ODM\MongoDB\DocumentManager;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;

/**
 * Event store for the Account aggregate, collection "account_events".
 *
 * Works with raw MongoDB documents (event documents have no fixed schema, so no ODM mapping):
 * {aggregateId, sequenceNumber, eventType, payload, occurredAt}
 *
 * Append safety: a unique index on (aggregateId, sequenceNumber) makes the store reject a duplicate
 * sequence number instead of silently overwriting a prior event.
 */
final class AccountEventStoreRepository implements AccountEventStoreRepositoryInterface
{
    private const string COLLECTION = 'account_events';
    private const int DUPLICATE_KEY = 11000;

    private readonly Collection $collection;
    private bool $indexesEnsured = false;

    public function __construct(DocumentManager $documentManager)
    {
        $this->collection = $documentManager->getClient()->selectCollection(
            (string) $documentManager->getConfiguration()->getDefaultDB(),
            self::COLLECTION,
        );
    }

    public function saveEvents(AccountId $accountId, array $newEvents, int $expectedVersion): array
    {
        if ([] === $newEvents) {
            return [];
        }

        $this->ensureIndexes();

        // Early, readable failure only. Not atomic (another writer can append right after this read) and never
        // used to number the new events - the unique index below is the real guard
        $currentVersion = $this->currentVersion($accountId);
        if ($currentVersion !== $expectedVersion) {
            throw new ConcurrencyConflictException($accountId->toString(), $expectedVersion, $currentVersion);
        }

        $documents = [];
        $storedEvents = [];
        // Numbered application-side, continuing from expectedVersion (not MAX(sequenceNumber) + 1 read from the
        // store: two concurrent appends would read the same max and collide)
        $sequenceNumber = $expectedVersion;

        foreach ($newEvents as $event) {
            ++$sequenceNumber;

            $documents[] = [
                'aggregateId' => $accountId->toString(),
                'sequenceNumber' => $sequenceNumber,
                'eventType' => self::eventType($event),
                'payload' => self::serializePayload($event),
                'occurredAt' => new UTCDateTime($event->occurredAt()),
            ];
            $storedEvents[] = new StoredEvent($event, $sequenceNumber, $event->occurredAt());
        }

        // Ordered insert stops at the first failure. A concurrent writer collides on expectedVersion + 1,
        // i.e. on the very first document, so nothing of this batch is written in that case.
        try {
            $this->collection->insertMany($documents, ['ordered' => true]);
        } catch (BulkWriteException $e) {
            // Duplicate (aggregateId, sequenceNumber): a concurrent writer appended after our version check
            foreach ($e->getWriteResult()->getWriteErrors() as $writeError) {
                if (self::DUPLICATE_KEY === $writeError->getCode()) {
                    throw new ConcurrencyConflictException($accountId->toString(), $expectedVersion);
                }
            }

            throw $e;
        }

        return $storedEvents;
    }

    public function loadEvents(AccountId $accountId): array
    {
        $cursor = $this->collection->find(
            ['aggregateId' => $accountId->toString()],
            [
                'sort' => ['sequenceNumber' => 1],
                // Plain PHP arrays regardless of the client's default type map
                'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
            ],
        );

        $storedEvents = [];
        foreach ($cursor as $document) {
            $occurredAt = self::toDateTime($document['occurredAt']);

            $storedEvents[] = new StoredEvent(
                self::deserialize($accountId, (string) $document['eventType'], $document['payload'], $occurredAt),
                (int) $document['sequenceNumber'],
                $occurredAt,
            );
        }

        return $storedEvents;
    }

    // sequenceNumber of the stream's last event, 0 if the stream is empty
    private function currentVersion(AccountId $accountId): int
    {
        $last = $this->collection->findOne(
            ['aggregateId' => $accountId->toString()],
            ['sort' => ['sequenceNumber' => -1], 'projection' => ['sequenceNumber' => 1]],
        );

        return null === $last ? 0 : (int) $last['sequenceNumber'];
    }

    // createIndex is idempotent: a no-op when an identical index already exists
    private function ensureIndexes(): void
    {
        if ($this->indexesEnsured) {
            return;
        }

        $this->collection->createIndex(
            ['aggregateId' => 1, 'sequenceNumber' => 1],
            ['unique' => true, 'name' => 'aggregateId_sequenceNumber_unique'],
        );
        $this->indexesEnsured = true;
    }

    private static function eventType(DomainEvent $event): string
    {
        return match (true) {
            $event instanceof AccountOpened => 'AccountOpened',
            $event instanceof AccountShared => 'AccountShared',
            $event instanceof MoneyDeposited => 'MoneyDeposited',
            $event instanceof MoneyWithdrawn => 'MoneyWithdrawn',
            $event instanceof WithdrawalCompensated => 'WithdrawalCompensated',
            $event instanceof RefundCredited => 'RefundCredited',
            default => throw new \LogicException(sprintf('Unsupported account event %s', $event::class)),
        };
    }

    /**
     * ownerId is the acting user (in AccountOpened also the first owner); newOwnerId is the co-owner added by
     * AccountShared. The owners set itself is never stored: Account rebuilds it from AccountOpened + AccountShared.
     * aggregateId and occurredAt are top-level fields, so they are not repeated here.
     *
     * @return array<string, mixed>
     */
    private static function serializePayload(DomainEvent $event): array
    {
        return match (true) {
            $event instanceof AccountOpened => [
                'ownerId' => $event->ownerId()->toString(),
                'initialAmount' => $event->initialAmount()->amount(),
            ],
            $event instanceof AccountShared => [
                'ownerId' => $event->ownerId()->toString(),
                'newOwnerId' => $event->newOwnerId()->toString(),
            ],
            $event instanceof MoneyDeposited,
                $event instanceof MoneyWithdrawn,
                $event instanceof WithdrawalCompensated,
                $event instanceof RefundCredited,
            => [
                'ownerId' => $event->ownerId()?->toString(),
                'amount' => $event->money()->amount(),
            ],
            default => throw new \LogicException(sprintf('Unsupported account event %s', $event::class)),
        };
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function deserialize(
        AccountId $accountId,
        string $eventType,
        array $payload,
        \DateTimeImmutable $occurredAt,
    ): DomainEvent {
        switch ($eventType) {
            case 'AccountOpened':
                return new AccountOpened(
                    accountId: $accountId,
                    ownerId: UserId::fromString((string) $payload['ownerId']),
                    initialAmount: self::money($payload['initialAmount']),
                    occurredAt: $occurredAt,
                );
            case 'AccountShared':
                return new AccountShared(
                    accountId: $accountId,
                    ownerId: UserId::fromString((string) $payload['ownerId']),
                    newOwnerId: UserId::fromString((string) $payload['newOwnerId']),
                    occurredAt: $occurredAt,
                );
            case 'MoneyDeposited':
                return new MoneyDeposited(
                    accountId: $accountId,
                    ownerId: self::actingUser($payload),
                    amount: self::money($payload['amount']),
                    occurredAt: $occurredAt,
                );
            case 'MoneyWithdrawn':
                return new MoneyWithdrawn(
                    accountId: $accountId,
                    ownerId: self::actingUser($payload),
                    amount: self::money($payload['amount']),
                    occurredAt: $occurredAt,
                );
            case 'WithdrawalCompensated':
                return new WithdrawalCompensated(
                    accountId: $accountId,
                    ownerId: self::actingUser($payload),
                    amount: self::money($payload['amount']),
                    occurredAt: $occurredAt,
                );
            case 'RefundCredited':
                return new RefundCredited(
                    accountId: $accountId,
                    ownerId: self::actingUser($payload),
                    amount: self::money($payload['amount']),
                    occurredAt: $occurredAt,
                );
            default:
                throw new \UnexpectedValueException(sprintf('Unknown account event type "%s"', $eventType));
        }
    }

    /**
     * Upcasting: money events written before the acting user was tracked have no ownerId.
     * They are not rewritten in the store and not attributed to anyone.
     *
     * @param array<string, mixed> $payload
     */
    private static function actingUser(array $payload): ?UserId
    {
        return isset($payload['ownerId']) ? UserId::fromString((string) $payload['ownerId']) : null;
    }

    // Amounts are stored as decimal strings. Events written before the switch to exact decimals
    // hold a BSON double: (string) gives its shortest decimal form ("100", "0.1"), which Money accepts.
    private static function money(mixed $stored): Money
    {
        return Money::fromString(\is_float($stored) ? self::floatToDecimal($stored) : (string) $stored);
    }

    private static function floatToDecimal(float $value): string
    {
        $text = (string) $value;

        return str_contains($text, 'E') ? rtrim(rtrim(sprintf('%.4F', $value), '0'), '.') : $text;
    }

    // BSON dates are stored in UTC with millisecond precision
    private static function toDateTime(UTCDateTime $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($date->toDateTime());
    }
}
