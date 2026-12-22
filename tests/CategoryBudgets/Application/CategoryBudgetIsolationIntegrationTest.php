<?php

declare(strict_types=1);

namespace App\Tests\CategoryBudgets\Application;

use App\Categories\Application\Command\CreateCategoryCommand;
use App\Categories\Application\Services\CategoryService;
use App\Categories\Domain\Exceptions\CategoryNotFoundException;
use App\CategoryBudgets\Application\Handlers\CategoryBudgetsProjectionHandler;
use App\CategoryBudgets\Application\Port\Out\CategoryBudgetView;
use App\CategoryBudgets\Application\Services\BudgetService;
use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Events\CategoryBudgetExceeded;
use App\CategoryBudgets\Domain\Exceptions\BudgetAlreadyDefinedException;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\CategoryBudgets\Infrastructure\Persistence\Adapters\CategoryBudgetProjectionAdapter;
use App\CategoryBudgets\Infrastructure\Persistence\Repository\BudgetEventStoreRepository;
use App\Categories\Domain\Repository\CategoryEventStoreRepositoryInterface;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use Doctrine\DBAL\Connection;
use Doctrine\ODM\MongoDB\DocumentManager;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Collection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Each (category, period) is its own CategoryBudget aggregate with its own event stream and its own
 * category_budgets_projection row. Runs against the real MongoDB (event store) and PostgreSQL (projection).
 * Every test uses a random far-future period and fresh categories, so runs never collide.
 */
#[Group('integration')]
final class CategoryBudgetIsolationIntegrationTest extends KernelTestCase
{
    private BudgetService $service;
    private BudgetEventStoreRepository $repository;
    private CategoryBudgetProjectionAdapter $projection;
    private CategoryBudgetsProjectionHandler $handler;
    private Collection $events;
    private Period $period;

    protected function setUp(): void
    {
        $documentManager = self::getContainer()->get(DocumentManager::class);
        $this->events = $documentManager->getClient()->selectCollection(
            (string) $documentManager->getConfiguration()->getDefaultDB(),
            'budget_events',
        );

        // Built by hand so the test holds the very same repository and projection adapter the service writes to
        $this->repository = new BudgetEventStoreRepository($documentManager);
        $this->projection = new CategoryBudgetProjectionAdapter(self::getContainer()->get(Connection::class));
        $this->handler = new CategoryBudgetsProjectionHandler($this->projection);
        $this->service = new BudgetService(
            $this->repository,
            $this->handler,
            self::getContainer()->get(CategoryEventStoreRepositoryInterface::class),
        );

        // Far-future years never collide with real data or other runs
        $this->period = new Period(random_int(3000, 9999), random_int(1, 12));
    }

    public function testDefineBudgetStoresOneEventInItsOwnStreamAndProjectsTheRow(): void
    {
        $categoryId = $this->createCategory();

        $this->service->defineBudget($this->period, $categoryId, Money::fromString('500'));

        $events = $this->repository->loadEvents($this->period, $categoryId);
        self::assertSame([CategoryBudgetDefined::class], self::classesOf($events));
        self::assertSame([1], array_map(static fn (StoredEvent $e): int => $e->sequenceNumber(), $events));

        $documents = $this->documents($categoryId);
        self::assertCount(1, $documents);
        self::assertSame('CategoryBudgetDefined', $documents[0]['eventType']);
        self::assertSame($categoryId->toString(), $documents[0]['categoryId']);
        self::assertSame('500.0000', $documents[0]['payload']['limitAmount']);

        $row = $this->row($categoryId);
        self::assertSame('500.0000', $row->limitAmount);
        self::assertSame('0.0000', $row->spentAmount);
        self::assertSame('500.0000', $row->remainingAmount);
        self::assertFalse($row->isExceeded);
        self::assertSame(1, $row->version);
    }

    // Spending in one category never mutates another category's spent total (Task 7)
    public function testSpendingInOneCategoryDoesNotTouchAnotherInTheSamePeriod(): void
    {
        $groceries = $this->createCategory();
        $rent = $this->createCategory();
        $this->service->defineBudget($this->period, $groceries, Money::fromString('100'));
        $this->service->defineBudget($this->period, $rent, Money::fromString('1000'));

        $this->spend($groceries, '120');

        self::assertSame(
            [CategoryBudgetDefined::class, CategoryBudgetConsumptionRecorded::class, CategoryBudgetExceeded::class],
            self::classesOf($this->repository->loadEvents($this->period, $groceries)),
        );
        self::assertSame([CategoryBudgetDefined::class], self::classesOf($this->repository->loadEvents($this->period, $rent)));

        $groceriesRow = $this->row($groceries);
        self::assertSame('120.0000', $groceriesRow->spentAmount);
        self::assertSame('-20.0000', $groceriesRow->remainingAmount);
        self::assertTrue($groceriesRow->isExceeded);
        self::assertSame(3, $groceriesRow->version);

        $rentRow = $this->row($rent);
        self::assertSame('0.0000', $rentRow->spentAmount);
        self::assertFalse($rentRow->isExceeded);
        self::assertSame(1, $rentRow->version);

        // Both rows are listed for the period
        self::assertCount(2, $this->projection->findByPeriod($this->period));
    }

    public function testSameCategoryInAnotherPeriodIsAnotherBudget(): void
    {
        $categoryId = $this->createCategory();
        $nextPeriod = new Period($this->period->year() + ($this->period->month() === 12 ? 1 : 0), $this->period->month() % 12 + 1);

        $this->service->defineBudget($this->period, $categoryId, Money::fromString('100'));
        $this->service->defineBudget($nextPeriod, $categoryId, Money::fromString('200'));

        self::assertSame('100.0000', $this->repository->findByPeriodAndCategory($this->period, $categoryId)?->limitAmount()->amount());
        self::assertSame('200.0000', $this->repository->findByPeriodAndCategory($nextPeriod, $categoryId)?->limitAmount()->amount());
    }

    // Design choice (Task 6): a duplicate (categoryId, period) is rejected with 409, never a silent overwrite
    public function testDuplicateDefinitionIsRejectedAndChangesNothing(): void
    {
        $categoryId = $this->createCategory();
        $this->service->defineBudget($this->period, $categoryId, Money::fromString('100'));

        try {
            $this->service->defineBudget($this->period, $categoryId, Money::fromString('999'));
            self::fail('Expected BudgetAlreadyDefinedException');
        } catch (BudgetAlreadyDefinedException) {
        }

        self::assertCount(1, $this->documents($categoryId));
        self::assertSame('100.0000', $this->row($categoryId)->limitAmount);
    }

    public function testUnknownCategoryIsRejectedAndNothingIsWritten(): void
    {
        $unknown = CategoryId::generate();

        try {
            $this->service->defineBudget($this->period, $unknown, Money::fromString('100'));
            self::fail('Expected CategoryNotFoundException');
        } catch (CategoryNotFoundException) {
        }

        self::assertSame([], $this->documents($unknown));
        self::assertSame([], $this->projection->findByPeriod($this->period));
    }

    public function testSecondNewBudgetForTheSameKeyIsAConflict(): void
    {
        $categoryId = CategoryId::generate();

        // Two requests that both saw "no budget yet" and each created its own aggregate
        $first = CategoryBudget::define($this->period, $categoryId, Money::fromString('100'));
        $second = CategoryBudget::define($this->period, $categoryId, Money::fromString('300'));

        $this->repository->saveEvents($this->period, $categoryId, $first->getDomainEvents(), 0);

        $this->expectException(ConcurrencyConflictException::class);
        $this->repository->saveEvents($this->period, $categoryId, $second->getDomainEvents(), 0);
    }

    // Upcasting: Lab 4-5 documents have no categoryId and old type names; they are read as Uncategorized events
    public function testLegacyEventsAreReadAsUncategorizedCategoryBudgetEvents(): void
    {
        $at = new UTCDateTime(new \DateTimeImmutable());
        $this->events->insertMany([
            ['period' => $this->period->toString(), 'budgetId' => Uuid::v4()->toRfc4122(), 'sequenceNumber' => 1, 'eventType' => 'BudgetDefined', 'payload' => ['limitAmount' => '100.0000'], 'occurredAt' => $at],
            ['period' => $this->period->toString(), 'budgetId' => Uuid::v4()->toRfc4122(), 'sequenceNumber' => 2, 'eventType' => 'BudgetConsumptionRecorded', 'payload' => ['amount' => '30.0000'], 'occurredAt' => $at],
            ['period' => $this->period->toString(), 'budgetId' => Uuid::v4()->toRfc4122(), 'sequenceNumber' => 3, 'eventType' => 'BudgetConsumptionRecorded', 'payload' => ['amount' => '20.0000'], 'occurredAt' => $at],
        ]);

        $events = $this->repository->loadEvents($this->period, CategoryId::uncategorized());

        self::assertSame(
            [CategoryBudgetDefined::class, CategoryBudgetConsumptionRecorded::class, CategoryBudgetConsumptionRecorded::class],
            self::classesOf($events),
        );
        foreach ($events as $storedEvent) {
            self::assertTrue($storedEvent->event()->categoryId()->isUncategorized());
        }
        // newSpent is restored as the running sum of the stream
        self::assertSame('30.0000', $events[1]->event()->newSpent()->amount());
        self::assertSame('50.0000', $events[2]->event()->newSpent()->amount());

        $budget = $this->repository->findByPeriodAndCategory($this->period, CategoryId::uncategorized());
        self::assertSame('50.0000', $budget?->amountSpent()->amount());
        self::assertSame(3, $budget?->version());
    }

    private function createCategory(): CategoryId
    {
        return self::getContainer()->get(CategoryService::class)
            ->create(new CreateCategoryCommand('Test category '.Uuid::v4()->toRfc4122()));
    }

    // What TransactionService does for the budget half of a transaction: load, record spending, save, project
    private function spend(CategoryId $categoryId, string $amount): void
    {
        $budget = $this->repository->findByPeriodAndCategory($this->period, $categoryId);
        self::assertNotNull($budget);
        $budget->recordSpending(Money::fromString($amount));

        $stored = $this->repository->saveEvents($this->period, $categoryId, $budget->getDomainEvents(), $budget->version());
        foreach ($stored as $storedEvent) {
            $this->handler->handle($storedEvent);
        }
    }

    private function row(CategoryId $categoryId): CategoryBudgetView
    {
        foreach ($this->projection->findByPeriod($this->period) as $row) {
            if ($row->categoryId === $categoryId->toString()) {
                return $row;
            }
        }
        self::fail('category_budgets_projection row expected for '.$categoryId->toString());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function documents(CategoryId $categoryId): array
    {
        return $this->events->find(
            ['period' => $this->period->toString(), 'categoryId' => $categoryId->toString()],
            ['sort' => ['sequenceNumber' => 1], 'typeMap' => ['root' => 'array', 'document' => 'array']],
        )->toArray();
    }

    /**
     * @param list<StoredEvent> $storedEvents
     *
     * @return list<class-string>
     */
    private static function classesOf(array $storedEvents): array
    {
        return array_map(static fn (StoredEvent $e): string => $e->event()::class, $storedEvents);
    }
}
