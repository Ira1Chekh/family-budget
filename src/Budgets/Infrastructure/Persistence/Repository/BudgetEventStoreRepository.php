<?php

declare(strict_types=1);

namespace App\Budgets\Infrastructure\Persistence\Repository;

use App\Budgets\Domain\Entities\Budget;
use App\Budgets\Domain\Events\BudgetConsumptionRecorded;
use App\Budgets\Domain\Events\BudgetDefined;
use App\Budgets\Domain\Events\BudgetExceeded;
use App\Budgets\Domain\Events\BudgetNoLongerExceeded;
use App\Budgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\Money;
use Doctrine\ODM\MongoDB\DocumentManager;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;

final class BudgetEventStoreRepository implements BudgetEventStoreRepositoryInterface
{
    private const string COLLECTION = 'budget_events';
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

    public function saveEvents(BudgetId $budgetId, array $newEvents, int $expectedVersion): array
    {
        if ([] === $newEvents) {
            return [];
        }

        $this->ensureIndexes();

        $period = $newEvents[0]->period();
        $currentVersion = $this->currentVersion($period);
        if ($currentVersion !== $expectedVersion) {
            throw new ConcurrencyConflictException($budgetId->toString(), $expectedVersion, $currentVersion);
        }

        $documents = [];
        $storedEvents = [];
        $sequenceNumber = $expectedVersion;

        foreach ($newEvents as $event) {
            ++$sequenceNumber;

            $documents[] = [
                'aggregateId' => $budgetId->toString(),
                'period' => $event->period()->toString(),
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
                    throw new ConcurrencyConflictException($budgetId->toString(), $expectedVersion);
                }
            }

            throw $e;
        }

        return $storedEvents;
    }

    public function loadEvents(Period $period): array
    {
        $cursor = $this->collection->find(
            ['period' => $period->toString()],
            [
                'sort' => ['sequenceNumber' => 1],
                'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
            ],
        );

        $storedEvents = [];
        foreach ($cursor as $document) {
            $occurredAt = self::toDateTime($document['occurredAt']);

            $storedEvents[] = new StoredEvent(
                self::deserialize(BudgetId::fromString((string) $document['aggregateId']), $period, (string) $document['eventType'], $document['payload'], $occurredAt),
                (int) $document['sequenceNumber'],
                $occurredAt,
            );
        }

        return $storedEvents;
    }

    public function findByPeriod(Period $period): ?Budget
    {
        $storedEvents = $this->loadEvents($period);

        return [] === $storedEvents ? null : Budget::rehydrate($storedEvents);
    }

    private function currentVersion(Period $period): int
    {
        $last = $this->collection->findOne(
            ['period' => $period->toString()],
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
            ['period' => 1, 'sequenceNumber' => 1],
            ['unique' => true, 'name' => 'period_sequenceNumber_unique'],
        );
        $this->indexesEnsured = true;
    }

    private static function eventType(DomainEvent $event): string
    {
        return match (true) {
            $event instanceof BudgetDefined => 'BudgetDefined',
            $event instanceof BudgetConsumptionRecorded => 'BudgetConsumptionRecorded',
            $event instanceof BudgetExceeded => 'BudgetExceeded',
            $event instanceof BudgetNoLongerExceeded => 'BudgetNoLongerExceeded',
            default => throw new \LogicException(sprintf('Unsupported budget event %s', $event::class)),
        };
    }

    private static function serializePayload(DomainEvent $event): array
    {
        return match (true) {
            $event instanceof BudgetDefined => [
                'limitAmount' => $event->limitAmount()->amount(),
            ],
            $event instanceof BudgetConsumptionRecorded => [
                'amount' => $event->amount()->amount(),
            ],
            $event instanceof BudgetExceeded => [
                'amountOver' => $event->amountOver()->amount(),
            ],
            $event instanceof BudgetNoLongerExceeded => [],
            default => throw new \LogicException(sprintf('Unsupported budget event %s', $event::class)),
        };
    }

    private static function deserialize(
        BudgetId $budgetId,
        Period $period,
        string $eventType,
        array $payload,
        \DateTimeImmutable $occurredAt,
    ): DomainEvent {
        switch ($eventType) {
            case 'BudgetDefined':
                return new BudgetDefined(
                    budgetId: $budgetId,
                    period: $period,
                    limitAmount: self::money($payload['limitAmount']),
                    occurredAt: $occurredAt,
                );
            case 'BudgetConsumptionRecorded':
                return new BudgetConsumptionRecorded(
                    budgetId: $budgetId,
                    period: $period,
                    amount: self::money($payload['amount']),
                    occurredAt: $occurredAt,
                );
            case 'BudgetExceeded':
                return new BudgetExceeded(
                    budgetId: $budgetId,
                    period: $period,
                    amountOver: self::money($payload['amountOver']),
                    occurredAt: $occurredAt,
                );
            case 'BudgetNoLongerExceeded':
                return new BudgetNoLongerExceeded(
                    budgetId: $budgetId,
                    period: $period,
                    occurredAt: $occurredAt,
                );
            default:
                throw new \UnexpectedValueException(sprintf('Unknown budget event type "%s"', $eventType));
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
