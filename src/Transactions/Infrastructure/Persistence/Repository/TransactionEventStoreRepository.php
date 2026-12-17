<?php

namespace App\Transactions\Infrastructure\Persistence\Repository;

use App\Accounts\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\Money;
use App\Transactions\Domain\Events\TransactionRecorded;
use App\Transactions\Domain\Repository\TransactionEventStoreRepositoryInterface;
use App\Transactions\Domain\ValueObjects\TransactionId;
use Doctrine\ODM\MongoDB\DocumentManager;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;

final class TransactionEventStoreRepository implements TransactionEventStoreRepositoryInterface
{
    private const string COLLECTION = 'transaction_events';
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

    public function saveEvents(TransactionId $transactionId, array $newEvents, int $expectedVersion): array
    {
        if ([] === $newEvents) {
            return [];
        }

        $this->ensureIndexes();

        $currentVersion = $this->currentVersion($transactionId);
        if ($currentVersion !== $expectedVersion) {
            throw new ConcurrencyConflictException($transactionId->toString(), $expectedVersion, $currentVersion);
        }

        $documents = [];
        $storedEvents = [];
        $sequenceNumber = $expectedVersion;

        foreach ($newEvents as $event) {
            ++$sequenceNumber;

            $documents[] = [
                'aggregateId' => $transactionId->toString(),
                'sequenceNumber' => $sequenceNumber,
                'eventType' => self::eventType($event),
                'payload' => self::serializePayload($event),
                'occurredAt' => new UTCDateTime($event->occurredAt()),
            ];
            $storedEvents[] = new StoredEvent($event, $sequenceNumber, $event->occurredAt());
        }

        try {
            $this->collection->insertMany($documents, ['ordered' => true]);
        } catch (BulkWriteException $e) {
            foreach ($e->getWriteResult()->getWriteErrors() as $writeError) {
                if (self::DUPLICATE_KEY === $writeError->getCode()) {
                    throw new ConcurrencyConflictException($transactionId->toString(), $expectedVersion);
                }
            }

            throw $e;
        }

        return $storedEvents;
    }

    private function currentVersion(TransactionId $transactionId): int
    {
        $last = $this->collection->findOne(
            ['aggregateId' => $transactionId->toString()],
            ['sort' => ['sequenceNumber' => -1], 'projection' => ['sequenceNumber' => 1]],
        );

        return null === $last ? 0 : (int) $last['sequenceNumber'];
    }

    private function ensureIndexes(): void
    {
        if ($this->indexesEnsured) {
            return;
        }

        $this->collection->createIndex(
            ['aggregateId' => 1, 'sequenceNumber' => 1],
            ['unique' => true, 'name' => 'aggregate_id_sequenceNumber_unique'],
        );
        $this->indexesEnsured = true;
    }

    private static function eventType(DomainEvent $event): string
    {
        return match (true) {
            $event instanceof TransactionRecorded => 'TransactionRecorded',
            default => throw new \LogicException(sprintf('Unsupported transaction event %s', $event::class)),
        };
    }

    private static function serializePayload(DomainEvent $event): array
    {
        return match (true) {
            $event instanceof TransactionRecorded => [
                'amount' => $event->amount()->amount(),
                'accountId' => $event->accountId()->toString(),
                'reference' => $event->reference(),
            ],
            default => throw new \LogicException(sprintf('Unsupported transaction event %s', $event::class)),
        };
    }

    public function loadEvents(TransactionId $transactionId): array
    {
        $cursor = $this->collection->find(
            ['aggregateId' => $transactionId->toString()],
            [
                'sort' => ['sequenceNumber' => 1],
                'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
            ],
        );

        $storedEvents = [];
        foreach ($cursor as $document) {
            $occurredAt = self::toDateTime($document['occurredAt']);

            $storedEvents[] = new StoredEvent(
                self::deserialize($transactionId, (string) $document['eventType'], $document['payload'], $occurredAt),
                (int) $document['sequenceNumber'],
                $occurredAt,
            );
        }

        return $storedEvents;
    }

    private static function deserialize(
        TransactionId $transactionId,
        string $eventType,
        array $payload,
        \DateTimeImmutable $occurredAt,
    ): DomainEvent {
        switch ($eventType) {
            case 'TransactionRecorded':
                return new TransactionRecorded(
                    transactionId: $transactionId,
                    accountId: AccountId::fromString((string) $payload['accountId']),
                    amount: self::money($payload['amount']),
                    reference: $payload['reference'],
                    occurredAt: $occurredAt,
                );
            default:
                throw new \UnexpectedValueException(sprintf('Unknown transaction event type "%s"', $eventType));
        }
    }

    private static function money(mixed $stored): Money
    {
        return Money::fromString(\is_float($stored) ? self::floatToDecimal($stored) : (string) $stored);
    }

    private static function floatToDecimal(float $value): string
    {
        $text = (string) $value;

        return str_contains($text, 'E') ? rtrim(rtrim(sprintf('%.4F', $value), '0'), '.') : $text;
    }

    private static function toDateTime(UTCDateTime $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($date->toDateTime());
    }
}
