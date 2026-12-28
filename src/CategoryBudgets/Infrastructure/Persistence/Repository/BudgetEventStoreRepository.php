<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Infrastructure\Persistence\Repository;

use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Events\BudgetPeriodClosed;
use App\CategoryBudgets\Domain\Events\BudgetRolledOver;
use App\CategoryBudgets\Domain\Events\CarryOverApplied;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Events\CategoryBudgetExceeded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetNoLongerExceeded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetRefunded;
use App\CategoryBudgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\TransactionId;
use Doctrine\ODM\MongoDB\DocumentManager;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;

/**
 * Event store of CategoryBudget streams; one stream per (period, categoryId).
 *
 * Upcasting of legacy events (Labs 4-5): documents written before categories existed have no categoryId field
 * and old event type names (BudgetDefined, BudgetConsumptionRecorded, BudgetExceeded, BudgetNoLongerExceeded).
 * They are not rewritten in the store: when read, they are routed to the system "Uncategorized" category
 * and turned into the current CategoryBudget* events. Legacy consumption events have no newSpent,
 * so it is restored as the running sum of the stream while reading.
 */
class BudgetEventStoreRepository implements BudgetEventStoreRepositoryInterface
{
    private const string COLLECTION = 'budget_events';
    private const int DUPLICATE_KEY = 11000;
    // Unique index of the Lab 4 per-period stream; it would reject a second category in the same period
    private const string LEGACY_INDEX = 'period_sequenceNumber_unique';
    private const array LEGACY_EVENT_TYPES = [
        'BudgetDefined' => 'CategoryBudgetDefined',
        'BudgetConsumptionRecorded' => 'CategoryBudgetConsumptionRecorded',
        'BudgetExceeded' => 'CategoryBudgetExceeded',
        'BudgetNoLongerExceeded' => 'CategoryBudgetNoLongerExceeded',
    ];
    private const array READ_OPTIONS = [
        'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
    ];

    private readonly Collection $collection;
    private bool $indexesEnsured = false;

    public function __construct(DocumentManager $documentManager)
    {
        $this->collection = $documentManager->getClient()->selectCollection(
            (string) $documentManager->getConfiguration()->getDefaultDB(),
            self::COLLECTION,
        );
    }

    public function saveEvents(Period $period, CategoryId $categoryId, array $newEvents, int $expectedVersion): array
    {
        if ([] === $newEvents) {
            return [];
        }

        $this->ensureIndexes();
        $currentVersion = $this->currentVersion($period, $categoryId);

        if ($currentVersion !== $expectedVersion) {
            throw new ConcurrencyConflictException($period->toString().' '.$categoryId->toString(), $expectedVersion, $currentVersion);
        }

        $documents = [];
        $storedEvents = [];
        $sequenceNumber = $expectedVersion;

        foreach ($newEvents as $event) {
            ++$sequenceNumber;

            if (!$event->period()->equals($period) || !$event->categoryId()->equals($categoryId)) {
                throw new \LogicException(sprintf(
                    'Event %s does not belong to category budget %s %s',
                    $event::class,
                    $period->toString(),
                    $categoryId->toString(),
                ));
            }

            $documents[] = [
                'period' => $period->toString(),
                'categoryId' => $categoryId->toString(),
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
                    throw new ConcurrencyConflictException($period->toString().' '.$categoryId->toString(), $expectedVersion);
                }
            }

            throw $e;
        }

        return $storedEvents;
    }

    public function loadEvents(Period $period, CategoryId $categoryId): array
    {
        $cursor = $this->collection->find(
            self::streamFilter($period, $categoryId),
            ['sort' => ['sequenceNumber' => 1]] + self::READ_OPTIONS,
        );

        return iterator_to_array(self::toStoredEvents($cursor), false);
    }

    public function loadAll(): iterable
    {
        // Ordered stream by stream; legacy documents (no categoryId) sort first, before the
        // Uncategorized documents that continue their streams, so sequence numbers stay in order
        $cursor = $this->collection->find(
            [],
            ['sort' => ['period' => 1, 'categoryId' => 1, 'sequenceNumber' => 1]] + self::READ_OPTIONS,
        );

        yield from self::toStoredEvents($cursor);
    }

    public function findByPeriodAndCategory(Period $period, CategoryId $categoryId): ?CategoryBudget
    {
        $storedEvents = $this->loadEvents($period, $categoryId);

        return [] === $storedEvents ? null : CategoryBudget::rehydrate($storedEvents);
    }

    public function getCategoriesIdsFromPeriod(Period $period): array
    {
        return $this->collection->distinct('categoryId', ['period' => $period->toString()]);
    }

    private function currentVersion(Period $period, CategoryId $categoryId): int
    {
        $last = $this->collection->findOne(
            self::streamFilter($period, $categoryId),
            ['sort' => ['sequenceNumber' => -1], 'projection' => ['sequenceNumber' => 1]],
        );

        return null === $last ? 0 : (int) $last['sequenceNumber'];
    }

    private function ensureIndexes(): void
    {
        if ($this->indexesEnsured) {
            return;
        }

        foreach ($this->collection->listIndexes() as $index) {
            if (self::LEGACY_INDEX === $index->getName()) {
                $this->collection->dropIndex(self::LEGACY_INDEX);
            }
        }

        $this->collection->createIndex(
            ['period' => 1, 'categoryId' => 1, 'sequenceNumber' => 1],
            ['unique' => true, 'name' => 'period_categoryId_sequenceNumber_unique'],
        );
        $this->indexesEnsured = true;
    }

    private static function eventType(DomainEvent $event): string
    {
        return match (true) {
            $event instanceof CategoryBudgetDefined => 'CategoryBudgetDefined',
            $event instanceof CategoryBudgetConsumptionRecorded => 'CategoryBudgetConsumptionRecorded',
            $event instanceof CategoryBudgetExceeded => 'CategoryBudgetExceeded',
            $event instanceof CategoryBudgetNoLongerExceeded => 'CategoryBudgetNoLongerExceeded',
            $event instanceof BudgetPeriodClosed => 'BudgetPeriodClosed',
            $event instanceof BudgetRolledOver => 'BudgetRolledOver',
            $event instanceof CarryOverApplied => 'CarryOverApplied',
            $event instanceof CategoryBudgetRefunded => 'CategoryBudgetRefunded',
            default => throw new \LogicException(sprintf('Unsupported budget event %s', $event::class)),
        };
    }

    private static function serializePayload(DomainEvent $event): array
    {
        return match (true) {
            $event instanceof CategoryBudgetDefined => [
                'limitAmount' => $event->limitAmount()->amount(),
            ],
            $event instanceof CategoryBudgetConsumptionRecorded => [
                'amount' => $event->amount()->amount(),
                'newSpent' => $event->newSpent()->amount(),
            ],
            $event instanceof CategoryBudgetExceeded => [
                'amountOver' => $event->amountOver()->amount(),
            ],
            $event instanceof CategoryBudgetNoLongerExceeded => [],
            $event instanceof BudgetPeriodClosed => [],
            $event instanceof BudgetRolledOver => [
                'toPeriod' => $event->toPeriod()->toString(),
                'amount' => $event->amount()->amount(),
            ],
            $event instanceof CarryOverApplied => [
                'fromPeriod' => $event->fromPeriod()->toString(),
                'amount' => $event->amount()->amount(),
            ],
            $event instanceof CategoryBudgetRefunded => [
                'transactionId' => $event->transactionId()->toString(),
                'amount' => $event->amount()->amount(),
            ],
            default => throw new \LogicException(sprintf('Unsupported budget event %s', $event::class)),
        };
    }

    /**
     * The Uncategorized stream also includes legacy documents, which have no categoryId field.
     *
     * @return array<string, mixed>
     */
    private static function streamFilter(Period $period, CategoryId $categoryId): array
    {
        if ($categoryId->isUncategorized()) {
            return [
                'period' => $period->toString(),
                '$or' => [
                    ['categoryId' => $categoryId->toString()],
                    ['categoryId' => ['$exists' => false]],
                ],
            ];
        }

        return ['period' => $period->toString(), 'categoryId' => $categoryId->toString()];
    }

    /**
     * @param iterable<array<string, mixed>> $documents ordered by sequenceNumber within each stream
     *
     * @return \Generator<StoredEvent>
     */
    private static function toStoredEvents(iterable $documents): \Generator
    {
        // Running spent total per stream, to restore newSpent of legacy consumption events
        $spentByStream = [];

        foreach ($documents as $document) {
            $period = Period::fromString((string) $document['period']);
            $categoryId = isset($document['categoryId'])
                ? CategoryId::fromString((string) $document['categoryId'])
                : CategoryId::uncategorized();
            $streamKey = $period->toString().'|'.$categoryId->toString();
            $occurredAt = self::toDateTime($document['occurredAt']);

            $event = self::deserialize(
                $period,
                $categoryId,
                self::upcastEventType((string) $document['eventType']),
                $document['payload'],
                $spentByStream[$streamKey] ?? Money::zero(),
                $occurredAt,
            );

            if ($event instanceof CategoryBudgetConsumptionRecorded) {
                $spentByStream[$streamKey] = $event->newSpent();
            }

            yield new StoredEvent($event, (int) $document['sequenceNumber'], $occurredAt);
        }
    }

    private static function upcastEventType(string $eventType): string
    {
        return self::LEGACY_EVENT_TYPES[$eventType] ?? $eventType;
    }

    private static function deserialize(
        Period $period,
        CategoryId $categoryId,
        string $eventType,
        array $payload,
        Money $spentBefore,
        \DateTimeImmutable $occurredAt,
    ): DomainEvent {
        switch ($eventType) {
            case 'CategoryBudgetDefined':
                return new CategoryBudgetDefined(
                    period: $period,
                    categoryId: $categoryId,
                    limitAmount: self::money($payload['limitAmount']),
                    occurredAt: $occurredAt,
                );
            case 'CategoryBudgetConsumptionRecorded':
                return new CategoryBudgetConsumptionRecorded(
                    period: $period,
                    categoryId: $categoryId,
                    amount: self::money($payload['amount']),
                    // Legacy events have no newSpent: it is the running sum of the stream
                    newSpent: isset($payload['newSpent'])
                        ? self::money($payload['newSpent'])
                        : $spentBefore->add(self::money($payload['amount'])),
                    occurredAt: $occurredAt,
                );
            case 'CategoryBudgetExceeded':
                return new CategoryBudgetExceeded(
                    period: $period,
                    categoryId: $categoryId,
                    amountOver: self::money($payload['amountOver']),
                    occurredAt: $occurredAt,
                );
            case 'CategoryBudgetNoLongerExceeded':
                return new CategoryBudgetNoLongerExceeded(
                    period: $period,
                    categoryId: $categoryId,
                    occurredAt: $occurredAt,
                );
            case 'BudgetPeriodClosed':
                return new BudgetPeriodClosed(
                    period: $period,
                    categoryId: $categoryId,
                    occurredAt: $occurredAt,
                );
            case 'BudgetRolledOver':
                return new BudgetRolledOver(
                    period: $period,
                    categoryId: $categoryId,
                    toPeriod: Period::fromString($payload['toPeriod']),
                    amount: self::money($payload['amount']),
                    occurredAt: $occurredAt,
                );
            case 'CarryOverApplied':
                return new CarryOverApplied(
                    period: $period,
                    fromPeriod: Period::fromString($payload['fromPeriod']),
                    categoryId: $categoryId,
                    amount: self::money($payload['amount']),
                    occurredAt: $occurredAt,
                );
            case 'CategoryBudgetRefunded':
                return new CategoryBudgetRefunded(
                    period: $period,
                    categoryId: $categoryId,
                    transactionId: TransactionId::fromString($payload['transactionId']),
                    amount: self::money($payload['amount']),
                    occurredAt: $occurredAt,
                );
            default:
                throw new \UnexpectedValueException(sprintf('Unknown category budget event type "%s"', $eventType));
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
