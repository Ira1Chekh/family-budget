<?php

declare(strict_types=1);

namespace App\Tests\Budgets\Application;

use App\Budgets\Application\Handlers\BudgetsProjectionHandler;
use App\Budgets\Application\Services\BudgetService;
use App\Budgets\Domain\Entities\Budget;
use App\Budgets\Domain\Events\BudgetConsumptionRecorded;
use App\Budgets\Domain\Events\BudgetDefined;
use App\Budgets\Domain\Events\BudgetExceeded;
use App\Budgets\Domain\Events\BudgetNoLongerExceeded;
use App\Budgets\Domain\Exceptions\BudgetNotFoundException;
use App\Budgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\Budgets\Domain\ValueObjects\Period;
use App\Budgets\Infrastructure\Persistence\Adapters\BudgetProjectionAdapter;
use App\Budgets\Infrastructure\Persistence\Repository\BudgetEventStoreRepository;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\Money;
use Doctrine\DBAL\Connection;
use Doctrine\ODM\MongoDB\DocumentManager;
use MongoDB\Collection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Integration contract for Lab 5:
 * Until the Transactions context exists, nothing upstream calls the Budget context, so these tests call
 * BudgetService::recordSpending(period, amount) directly. In Lab 5 this direct call is replaced by the
 * Transactions context: when a spending transaction is recorded (money withdrawn from an account), it must
 * call BudgetService::recordSpending() with the transaction's period and amount. Whatever triggers the call,
 * the observable effect must be the one asserted here: the spend is appended to the budget's event stream,
 * amountSpent grows, overBudget follows the limit, the budgets_projection row reflects it, and a spend for
 * a period without a budget fails with BudgetNotFoundException and writes nothing.
 *
 * Runs against the real MongoDB configured through MONGO_URI. Events are never deleted by the app:
 * the fixed period 2026-05 is cleaned up before each test, the other tests use a random period.
 */
#[Group('integration')]
final class BudgetIsolationIntegrationTest extends KernelTestCase
{
    private const string PERIOD = '2026-05';

    private BudgetService $service;
    private BudgetEventStoreRepositoryInterface $repository;
    private Collection $events;
    private Connection $connection;
    private BudgetProjectionAdapter $projection;

    protected function setUp(): void
    {
        $documentManager = self::getContainer()->get(DocumentManager::class);
        $this->events = $documentManager->getClient()->selectCollection(
            (string) $documentManager->getConfiguration()->getDefaultDB(),
            'budget_events',
        );

        // The fixed period must start empty, otherwise a second run upserts into the previous run's budget
        $this->events->deleteMany(['period' => self::PERIOD]);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM budgets_projection WHERE period = :period', ['period' => self::PERIOD]);

        // Built by hand so the test holds the very same repository and projection adapter the service writes to
        $this->repository = new BudgetEventStoreRepository($documentManager);
        $this->projection = new BudgetProjectionAdapter($this->connection);
        $this->service = new BudgetService($this->repository, new BudgetsProjectionHandler($this->projection));
    }

    public function testDefineSpendAndRedefineIsStoredAsOneStream(): void
    {
        $period = self::randomPeriod();

        $budgetId = $this->service->defineBudget($period, Money::fromString('100'));
        $this->service->recordSpending($period, Money::fromString('120'));
        // Second define for the same period: same budget, spent amount kept
        $sameId = $this->service->defineBudget($period, Money::fromString('200'));

        self::assertSame($budgetId->toString(), $sameId->toString());

        $events = $this->repository->loadEvents($period);
        self::assertSame(
            [BudgetDefined::class, BudgetConsumptionRecorded::class, BudgetExceeded::class, BudgetDefined::class, BudgetNoLongerExceeded::class],
            array_map(static fn (StoredEvent $e): string => $e->event()::class, $events),
        );
        self::assertSame([1, 2, 3, 4, 5], array_map(static fn (StoredEvent $e): int => $e->sequenceNumber(), $events));
        self::assertSame('20.0000', $events[2]->event()->amountOver()->amount());

        $budget = $this->repository->findByPeriod($period);
        self::assertNotNull($budget);
        self::assertSame('120.0000', $budget->amountSpent()->amount());
        self::assertSame('200.0000', $budget->limitAmount()->amount());
        self::assertFalse($budget->isOverBudget());
        self::assertSame(5, $budget->version());

        // Projection: redefinition kept spent_amount, BudgetNoLongerExceeded cleared is_exceeded
        $row = $this->projection->findByPeriod($period);
        self::assertNotNull($row);
        self::assertSame('200.0000', $row->limitAmount);
        self::assertSame('120.0000', $row->spentAmount);
        self::assertFalse($row->isExceeded);
        self::assertSame(5, $row->version);

        // Redelivery of already applied events is a no-op, including the first BudgetDefined
        foreach ($events as $storedEvent) {
            (new BudgetsProjectionHandler($this->projection))->handle($storedEvent);
        }
        self::assertEquals($row, $this->projection->findByPeriod($period));
    }

    // T09 end to end: the flag flips on redefinition through events stored in the event store and the projection
    public function testRedefinitionFlipsTheFlagThroughEvents(): void
    {
        $period = self::randomPeriod();
        $this->service->defineBudget($period, Money::fromString('100'));
        $this->service->recordSpending($period, Money::fromString('80'));

        // Lower below spent: BudgetExceeded
        $this->service->defineBudget($period, Money::fromString('50'));
        self::assertTrue($this->repository->findByPeriod($period)?->isOverBudget());
        self::assertTrue($this->projection->findByPeriod($period)?->isExceeded);

        // Raise back: BudgetNoLongerExceeded
        $this->service->defineBudget($period, Money::fromString('100'));
        self::assertFalse($this->repository->findByPeriod($period)?->isOverBudget());
        self::assertFalse($this->projection->findByPeriod($period)?->isExceeded);

        $documents = $this->events->find(['period' => $period->toString()], ['sort' => ['sequenceNumber' => 1]])->toArray();
        self::assertSame(
            ['BudgetDefined', 'BudgetConsumptionRecorded', 'BudgetDefined', 'BudgetExceeded', 'BudgetDefined', 'BudgetNoLongerExceeded'],
            array_map(static fn ($document): string => $document['eventType'], $documents),
        );
        self::assertSame('30.0000', $documents[3]['payload']['amountOver']);
        self::assertSame(6, $this->projection->findByPeriod($period)?->version);
    }

    public function testRecordSpendingIncreasesAmountSpent(): void
    {
        $period = Period::fromString(self::PERIOD);
        $this->service->defineBudget($period, Money::fromString('1000'));

        $this->service->recordSpending($period, Money::fromString('150'));

        // Rehydrated aggregate
        $budget = $this->repository->findByPeriod($period);
        self::assertNotNull($budget);
        self::assertSame('150.0000', $budget->amountSpent()->amount());
        self::assertFalse($budget->isOverBudget());

        // Raw event store documents: the spend is stored as its own event, no BudgetExceeded
        $documents = $this->events->find(['period' => self::PERIOD], ['sort' => ['sequenceNumber' => 1]])->toArray();
        self::assertSame(['BudgetDefined', 'BudgetConsumptionRecorded'], array_map(
            static fn ($document): string => $document['eventType'],
            $documents,
        ));
        self::assertSame('150.0000', $documents[1]['payload']['amount']);

        // Read model: the budgets_projection row for 2026-05
        $row = $this->projection->findByPeriod($period);
        self::assertNotNull($row);
        self::assertSame('1000.0000', $row->limitAmount);
        self::assertSame('150.0000', $row->spentAmount);
        self::assertFalse($row->isExceeded);
        self::assertSame(2, $row->version);
    }

    // Undefined period: a domain error, and nothing is written
    public function testSpendingWithoutBudgetThrowsAndStoresNothing(): void
    {
        $period = self::randomPeriod();

        try {
            $this->service->recordSpending($period, Money::fromString('10'));
            self::fail('Expected BudgetNotFoundException');
        } catch (BudgetNotFoundException) {
        }

        self::assertSame(0, $this->events->countDocuments(['period' => $period->toString()]));
        self::assertNull($this->projection->findByPeriod($period), 'No budgets_projection row must be written');
    }

    public function testSecondNewBudgetForTheSamePeriodIsAConflict(): void
    {
        $period = self::randomPeriod();

        // Two requests that both saw "no budget yet" and each created its own aggregate
        $first = Budget::define($period, Money::fromString('100'));
        $second = Budget::define($period, Money::fromString('300'));

        $this->repository->saveEvents($first->budgetId(), $first->getDomainEvents(), 0);

        $this->expectException(ConcurrencyConflictException::class);
        $this->repository->saveEvents($second->budgetId(), $second->getDomainEvents(), 0);
    }

    private static function randomPeriod(): Period
    {
        // Far-future years never collide with the fixed period 2026-05
        return new Period(random_int(3000, 9999), random_int(1, 12));
    }
}
