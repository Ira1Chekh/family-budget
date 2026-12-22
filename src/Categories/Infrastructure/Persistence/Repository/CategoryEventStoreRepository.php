<?php

declare(strict_types=1);

namespace App\Categories\Infrastructure\Persistence\Repository;

use App\Categories\Domain\Events\CategoryCreated;
use App\Categories\Domain\Repository\CategoryEventStoreRepositoryInterface;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Infrastructure\Persistence\MongoTransactionManager;
use Doctrine\ODM\MongoDB\DocumentManager;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;

class CategoryEventStoreRepository implements CategoryEventStoreRepositoryInterface
{
    private const string COLLECTION = 'category_events';
    private const int DUPLICATE_KEY = 11000;

    private readonly Collection $collection;
    private bool $indexesEnsured = false;

    public function __construct(
        DocumentManager $documentManager,
        private readonly MongoTransactionManager $transactionManager,
    ) {
        $this->collection = $documentManager->getClient()->selectCollection(
            (string) $documentManager->getConfiguration()->getDefaultDB(),
            self::COLLECTION,
        );
    }

    public function saveEvents(CategoryId $categoryId, array $newEvents, int $expectedVersion): array
    {
        if ([] === $newEvents) {
            return [];
        }

        $this->ensureIndexes();

        $currentVersion = $this->currentVersion($categoryId);
        if ($currentVersion !== $expectedVersion) {
            throw new ConcurrencyConflictException($categoryId->toString(), $expectedVersion, $currentVersion);
        }

        $documents = [];
        $storedEvents = [];
        $sequenceNumber = $expectedVersion;

        foreach ($newEvents as $event) {
            ++$sequenceNumber;

            $documents[] = [
                'aggregateId' => $categoryId->toString(),
                'name' => $event->name(),
                'sequenceNumber' => $sequenceNumber,
                'eventType' => self::eventType($event),
                'payload' => self::serializePayload($event),
                'occurredAt' => new UTCDateTime($event->occurredAt()),
            ];
            $storedEvents[] = new StoredEvent($event, $sequenceNumber, $event->occurredAt());
        }

        try {
            $this->collection->insertMany($documents, ['ordered' => true] + $this->transactionManager->sessionOptions());
        } catch (BulkWriteException $e) {
            foreach ($e->getWriteResult()->getWriteErrors() as $writeError) {
                if (self::DUPLICATE_KEY === $writeError->getCode()) {
                    throw new ConcurrencyConflictException($categoryId->toString(), $expectedVersion);
                }
            }

            throw $e;
        }

        return $storedEvents;
    }

    public function loadEvents(CategoryId $categoryId): array
    {
        $cursor = $this->collection->find(
            ['aggregateId' => $categoryId->toString()],
            [
                'sort' => ['sequenceNumber' => 1],
                'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
            ],
        );

        $storedEvents = [];
        foreach ($cursor as $document) {
            $occurredAt = self::toDateTime($document['occurredAt']);

            $storedEvents[] = new StoredEvent(
                self::deserialize(CategoryId::fromString((string) $document['aggregateId']), $document['name'], (string) $document['eventType'], $document['payload'], $occurredAt),
                (int) $document['sequenceNumber'],
                $occurredAt,
            );
        }

        return $storedEvents;
    }

    private function currentVersion(CategoryId $categoryId): int
    {
        $last = $this->collection->findOne(
            ['aggregateId' => $categoryId->toString()],
            ['sort' => ['sequenceNumber' => -1], 'projection' => ['sequenceNumber' => 1]] + $this->transactionManager->sessionOptions(),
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
            ['unique' => true, 'name' => 'aggregateId_sequenceNumber_unique'],
        );
        $this->indexesEnsured = true;
    }

    private static function eventType(DomainEvent $event): string
    {
        return match (true) {
            $event instanceof CategoryCreated => 'CategoryCreated',
            default => throw new \LogicException(sprintf('Unsupported category event %s', $event::class)),
        };
    }

    private static function serializePayload(DomainEvent $event): array
    {
        return match (true) {
            $event instanceof CategoryCreated => [],
            default => throw new \LogicException(sprintf('Unsupported category event %s', $event::class)),
        };
    }

    private static function deserialize(
        CategoryId $categoryId,
        string $name,
        string $eventType,
        array $payload,
        \DateTimeImmutable $occurredAt,
    ): DomainEvent {
        switch ($eventType) {
            case 'CategoryCreated':
                return new CategoryCreated(
                    categoryId: $categoryId,
                    name: $name,
                    occurredAt: $occurredAt,
                );
            default:
                throw new \UnexpectedValueException(sprintf('Unknown category event type "%s"', $eventType));
        }
    }

    private static function toDateTime(UTCDateTime $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($date->toDateTime());
    }

}
