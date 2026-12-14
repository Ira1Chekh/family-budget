<?php

declare(strict_types=1);

namespace App\Tests\Budgets\Application;

use App\Budgets\Application\Handlers\BudgetsProjectionHandler;
use App\Budgets\Application\Port\Out\BudgetProjectionStore;
use App\Budgets\Application\Services\BudgetService;
use App\Budgets\Domain\Entities\Budget;
use App\Budgets\Domain\Events\BudgetConsumptionRecorded;
use App\Budgets\Domain\Events\BudgetDefined;
use App\Budgets\Domain\Events\BudgetExceeded;
use App\Budgets\Domain\Events\BudgetNoLongerExceeded;
use App\Budgets\Domain\Exceptions\BudgetNotFoundException;
use App\Budgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\Money;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit test of the application service: load -> execute -> save -> publish to the projection, no databases.
 * The repository is a mock. BudgetsProjectionHandler is final, so instead of mocking it the real handler is
 * wired to a recording BudgetProjectionStore: the recorded calls show exactly what the service published.
 */
final class BudgetServiceTest extends TestCase
{
    private BudgetEventStoreRepositoryInterface&MockObject $repository;
    private RecordingProjectionStore $projection;
    private BudgetService $service;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(BudgetEventStoreRepositoryInterface::class);
        $this->projection = new RecordingProjectionStore();
        $this->service = new BudgetService($this->repository, new BudgetsProjectionHandler($this->projection));
    }

    public function testDefineBudgetForANewPeriodCreatesTheBudget(): void
    {
        $period = new Period(2026, 5);
        $this->repository->expects(self::once())->method('findByPeriod')->with($period)->willReturn(null);
        $saved = $this->expectSave(expectedVersion: 0);

        $budgetId = $this->service->defineBudget($period, Money::fromString('1000'));

        self::assertSame([BudgetDefined::class], self::types($saved->events));
        self::assertSame($budgetId->toString(), $saved->budgetId?->toString());
        self::assertSame([['upsertDefinition', '2026-05', '1000.0000', 1]], $this->projection->calls);
    }

    public function testDefineBudgetForAnExistingPeriodRedefinesTheSameBudget(): void
    {
        $existing = self::loaded(limit: '1000', spent: '300');
        $this->repository->method('findByPeriod')->willReturn($existing);
        $saved = $this->expectSave(expectedVersion: 2);

        $budgetId = $this->service->defineBudget(new Period(2026, 5), Money::fromString('500'));

        self::assertSame($existing->budgetId()->toString(), $budgetId->toString());
        self::assertSame([BudgetDefined::class], self::types($saved->events));
        self::assertSame([['upsertDefinition', '2026-05', '500.0000', 3]], $this->projection->calls);
    }

    public function testRecordSpendingUnderTheLimitSavesOnlyTheConsumption(): void
    {
        $this->repository->method('findByPeriod')->willReturn(self::loaded(limit: '1000', spent: '0'));
        $saved = $this->expectSave(expectedVersion: 1);

        $this->service->recordSpending(new Period(2026, 5), Money::fromString('150'));

        self::assertSame([BudgetConsumptionRecorded::class], self::types($saved->events));
        self::assertSame([['addSpending', '2026-05', '150.0000', 2]], $this->projection->calls);
    }

    // T01 through the service: the overspend is saved, not rejected, and both events reach the projection in order
    public function testRecordSpendingOverTheLimitSavesAndPublishesConsumptionThenExceeded(): void
    {
        $this->repository->method('findByPeriod')->willReturn(self::loaded(limit: '100', spent: '80'));
        $saved = $this->expectSave(expectedVersion: 2);

        $this->service->recordSpending(new Period(2026, 5), Money::fromString('50'));

        self::assertSame([BudgetConsumptionRecorded::class, BudgetExceeded::class], self::types($saved->events));
        self::assertSame(
            [['addSpending', '2026-05', '50.0000', 3], ['markExceeded', '2026-05', 4]],
            $this->projection->calls,
        );
    }

    // T09 through the service: the aggregate decides, the service just saves and publishes both events
    public function testLoweringTheLimitBelowSpentSavesAndPublishesDefinedThenExceeded(): void
    {
        $this->repository->method('findByPeriod')->willReturn(self::loaded(limit: '100', spent: '80'));
        $saved = $this->expectSave(expectedVersion: 2);

        $this->service->defineBudget(new Period(2026, 5), Money::fromString('50'));

        self::assertSame([BudgetDefined::class, BudgetExceeded::class], self::types($saved->events));
        self::assertSame(
            [['upsertDefinition', '2026-05', '50.0000', 3], ['markExceeded', '2026-05', 4]],
            $this->projection->calls,
        );
    }

    public function testRaisingTheLimitAfterOverspendSavesAndPublishesDefinedThenNoLongerExceeded(): void
    {
        // defined 100, spent 150, exceeded: version 3
        $this->repository->method('findByPeriod')->willReturn(self::loaded(limit: '100', spent: '150'));
        $saved = $this->expectSave(expectedVersion: 3);

        $this->service->defineBudget(new Period(2026, 5), Money::fromString('200'));

        self::assertSame([BudgetDefined::class, BudgetNoLongerExceeded::class], self::types($saved->events));
        self::assertSame(
            [['upsertDefinition', '2026-05', '200.0000', 4], ['markNoLongerExceeded', '2026-05', 5]],
            $this->projection->calls,
        );
    }

    public function testRecordSpendingWithoutBudgetPersistsAndPublishesNothing(): void
    {
        $this->repository->method('findByPeriod')->willReturn(null);
        $this->repository->expects(self::never())->method('saveEvents');

        try {
            $this->service->recordSpending(new Period(2026, 5), Money::fromString('10'));
            self::fail('Expected BudgetNotFoundException');
        } catch (BudgetNotFoundException) {
        }

        self::assertSame([], $this->projection->calls);
    }

    public function testConcurrencyConflictIsNotPublished(): void
    {
        $this->repository->method('findByPeriod')->willReturn(self::loaded(limit: '100', spent: '0'));
        $this->repository->expects(self::once())->method('saveEvents')->willThrowException(new ConcurrencyConflictException('budget', 1, 2));

        try {
            $this->service->recordSpending(new Period(2026, 5), Money::fromString('10'));
            self::fail('Expected ConcurrencyConflictException');
        } catch (ConcurrencyConflictException) {
        }

        self::assertSame([], $this->projection->calls);
    }

    /**
     * Expects exactly one saveEvents call with the given version; it "stores" the events with the next
     * sequence numbers, like the real event store, and captures what was saved.
     */
    private function expectSave(int $expectedVersion): SavedEvents
    {
        $saved = new SavedEvents();
        $this->repository->expects(self::once())
            ->method('saveEvents')
            ->with(self::anything(), self::anything(), $expectedVersion)
            ->willReturnCallback(static function (BudgetId $budgetId, array $events, int $version) use ($saved): array {
                $saved->budgetId = $budgetId;
                $saved->events = $events;

                return array_map(
                    static fn (DomainEvent $event, int $i): StoredEvent => new StoredEvent($event, $version + $i + 1, $event->occurredAt()),
                    $events,
                    array_keys($events),
                );
            });

        return $saved;
    }

    // A budget for 2026-05 as the repository returns it: rehydrated, version = number of stored events
    // (BudgetDefined, BudgetConsumptionRecorded if spent > 0, BudgetExceeded if spent > limit)
    private static function loaded(string $limit, string $spent): Budget
    {
        $id = BudgetId::generate();
        $period = new Period(2026, 5);
        $at = new \DateTimeImmutable();

        $events = [new BudgetDefined($id, $period, Money::fromString($limit), $at)];
        if ('0' !== $spent) {
            $events[] = new BudgetConsumptionRecorded($id, $period, Money::fromString($spent), $at);
        }
        // An overspent stream carries its BudgetExceeded, as the live aggregate would have recorded it
        if (Money::fromString($spent)->isGreaterThan(Money::fromString($limit))) {
            $events[] = new BudgetExceeded($id, $period, Money::fromString($spent)->subtract(Money::fromString($limit)), $at);
        }

        return Budget::rehydrate(array_map(
            static fn (DomainEvent $event, int $i): StoredEvent => new StoredEvent($event, $i + 1, $at),
            $events,
            array_keys($events),
        ));
    }

    /**
     * @param list<DomainEvent> $events
     * @return list<class-string>
     */
    private static function types(array $events): array
    {
        return array_map(static fn (DomainEvent $e): string => $e::class, $events);
    }
}

final class SavedEvents
{
    public ?BudgetId $budgetId = null;
    /** @var list<DomainEvent> */
    public array $events = [];
}

final class RecordingProjectionStore implements BudgetProjectionStore
{
    /** @var list<list<int|string>> */
    public array $calls = [];

    public function upsertDefinition(Period $period, BudgetId $budgetId, Money $limitAmount, int $sequenceNumber): void
    {
        $this->calls[] = ['upsertDefinition', $period->toString(), $limitAmount->amount(), $sequenceNumber];
    }

    public function addSpending(Period $period, Money $amount, int $sequenceNumber): void
    {
        $this->calls[] = ['addSpending', $period->toString(), $amount->amount(), $sequenceNumber];
    }

    public function markExceededFlag(Period $period, int $sequenceNumber, bool $isExceeded): void
    {
        $this->calls[] = [$isExceeded ? 'markExceeded' : 'markNoLongerExceeded', $period->toString(), $sequenceNumber];
    }
}
