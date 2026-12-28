<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\MoneyWithdrawn;
use App\Accounts\Domain\Events\WithdrawalCompensated;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\CategoryBudgets\Infrastructure\Persistence\Repository\BudgetEventStoreRepository;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\TransactionId;
use App\Tests\Integration\Support\ApiTestHelpers;
use App\Transactions\Domain\Events\TransactionRecorded;
use App\Transactions\Domain\Repository\TransactionEventStoreRepositoryInterface;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

/**
 * Acceptance tests for POST /transactions and GET /accounts/{id}/transactions, end-to-end through the HTTP stack:
 * HTTP -> TransactionService -> account + category budget + transaction event streams (MongoDB)
 *      -> projection handlers -> accounts_projection, category_budgets_projection, transactions_projection (PostgreSQL).
 *
 * "Now" is pinned with mockTime() to a random far-future month: the service picks the budget of the current
 * period, and every test creates its own categories, so runs never collide.
 * The Lab 6 multi-category invariants (independence, overdraft, no-budget policy) are in MultiCategoryTransactionFlowTest.
 */
#[Group('integration')]
final class TransactionControllerTest extends WebTestCase
{
    use ApiTestHelpers;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private string $period;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        // TransactionService reads "now" from the clock service, which follows this mocked global clock
        $this->period = self::randomPeriod();
        self::mockTime($this->period.'-15 12:00:00 UTC');
    }

    public function testSuccessfulTransactionUpdatesBothAggregatesAndProjections(): void
    {
        // Arrange: an account with 1000 and a budget of 500 for the category in the current (mocked) period
        $accountId = $this->openAccount(1000);
        $categoryId = $this->createCategory();
        $this->defineBudget($categoryId, $this->period, 500);

        // Act
        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $categoryId, 'amount' => 50.00, 'description' => 'groceries']);

        // Assert: the response carries the new transaction id and both updated figures
        self::assertResponseStatusCodeSame(201);
        $body = $this->json();
        self::assertTrue(Uuid::isValid($body['transactionId']));
        self::assertEquals(950, $body['accountBalance']);
        self::assertEquals(50, $body['budgetSpent']);

        // Event streams (source of truth): each aggregate got its own new event in its own stream
        self::assertSame([AccountOpened::class, MoneyWithdrawn::class], $this->accountEventTypes($accountId));
        self::assertSame([CategoryBudgetDefined::class, CategoryBudgetConsumptionRecorded::class], $this->budgetEventTypes($categoryId));

        $transactionEvents = $this->transactionEventStore()->loadEvents(TransactionId::fromString($body['transactionId']));
        self::assertCount(1, $transactionEvents);
        $recorded = $transactionEvents[0]->event();
        self::assertInstanceOf(TransactionRecorded::class, $recorded);
        self::assertSame($accountId, $recorded->accountId()->toString());
        self::assertSame($categoryId, $recorded->categoryId()->toString());
        self::assertSame('50.0000', $recorded->amount()->amount());
        self::assertSame('groceries', $recorded->description());

        // Projections (read side), read straight from PostgreSQL, not through the API
        self::assertSame('950.0000', $this->accountBalanceInProjection($accountId));
        self::assertSame('50.0000', $this->budgetSpentInProjection($categoryId));
        self::assertSame(
            ['account_id' => $accountId, 'category_id' => $categoryId, 'amount' => '50.0000', 'description' => 'groceries'],
            $this->transactionRowInProjection($body['transactionId']),
        );
    }

    public function testUnknownCategoryIsRejectedWithoutChanges(): void
    {
        $accountId = $this->openAccount(1000);

        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => Uuid::v4()->toRfc4122(), 'amount' => 50]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('category-not-found', $this->json()['error']);
        self::assertSame([AccountOpened::class], $this->accountEventTypes($accountId));
        self::assertSame('1000.0000', $this->accountBalanceInProjection($accountId));
    }

    public function testUnknownAccountIsRejected(): void
    {
        $categoryId = $this->createCategory();

        $this->post('/transactions', ['accountId' => Uuid::v4()->toRfc4122(), 'categoryId' => $categoryId, 'amount' => 50]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame('account-not-found', $this->json()['error']);
    }

    public function testMalformedInputIsRejectedWith400(): void
    {
        $accountId = $this->openAccount(1000);
        $categoryId = $this->createCategory();

        // categoryId is required
        $this->post('/transactions', ['accountId' => $accountId, 'amount' => 50]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid-input', $this->json()['error']);

        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $categoryId, 'amount' => 0]);
        self::assertResponseStatusCodeSame(400);

        self::assertSame([AccountOpened::class], $this->accountEventTypes($accountId));
    }

    public function testInsufficientBalanceRejectsTransactionWithoutChanges(): void
    {
        $accountId = $this->openAccount(100);
        $categoryId = $this->createCategory();
        $this->defineBudget($categoryId, $this->period, 500);

        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $categoryId, 'amount' => 150.00]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('insufficient-funds', $this->json()['error']);

        self::assertSame([AccountOpened::class], $this->accountEventTypes($accountId));
        self::assertSame([CategoryBudgetDefined::class], $this->budgetEventTypes($categoryId));

        self::assertSame('100.0000', $this->accountBalanceInProjection($accountId));
        self::assertSame('0.0000', $this->budgetSpentInProjection($categoryId));
    }

    public function testCompensationWorksAsExpected(): void
    {
        // Hand-written failing test double: a decorator around the real repository. Everything goes to the real
        // store until failOnSave is switched on; from then on only saveEvents fails (reads keep working, so the
        // service still finds the budget and gets as far as the budget write)
        $realBudgetStore = new BudgetEventStoreRepository(self::getContainer()->get(DocumentManager::class));
        $failingBudgetStore = new class($realBudgetStore) implements BudgetEventStoreRepositoryInterface {
            public bool $failOnSave = false;

            public function __construct(private BudgetEventStoreRepositoryInterface $inner)
            {
            }

            public function saveEvents(Period $period, CategoryId $categoryId, array $newEvents, int $expectedVersion): array
            {
                if ($this->failOnSave) {
                    throw new \RuntimeException('Mongo is down');
                }

                return $this->inner->saveEvents($period, $categoryId, $newEvents, $expectedVersion);
            }

            public function loadEvents(Period $period, CategoryId $categoryId): array
            {
                return $this->inner->loadEvents($period, $categoryId);
            }

            public function loadAll(): iterable
            {
                return $this->inner->loadAll();
            }

            public function findByPeriodAndCategory(Period $period, CategoryId $categoryId): ?CategoryBudget
            {
                return $this->inner->findByPeriodAndCategory($period, $categoryId);
            }

            public function getCategoriesIdsFromPeriod(Period $period): array
            {
                return $this->inner->getCategoriesIdsFromPeriod($period);
            }
        };
        // Swap BEFORE the first request: a service the container has already created cannot be replaced.
        // Swap the concrete service id, not the interface: the compiled container resolves the alias to this id,
        // so BudgetService and TransactionService both receive the decorator. The swap survives the requests
        // below because setUp() disables the kernel reboot between requests
        self::getContainer()->set(BudgetEventStoreRepository::class, $failingBudgetStore);

        // Arrange: the budget is really stored (the decorator still passes writes through)
        $accountId = $this->openAccount(1000);
        $categoryId = $this->createCategory();
        $this->defineBudget($categoryId, $this->period, 500);

        // From now on the budget write fails
        $failingBudgetStore->failOnSave = true;

        // Act
        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $categoryId, 'amount' => 50.00]);

        // Assert: the request failed with 503 and the structured error
        self::assertResponseStatusCodeSame(503);
        self::assertSame('transaction-compensated', $this->json()['error']);

        // The withdrawal was stored and then reversed by a compensating event; the budget stream is untouched
        self::assertSame(
            [AccountOpened::class, MoneyWithdrawn::class, WithdrawalCompensated::class],
            $this->accountEventTypes($accountId),
        );
        self::assertSame([CategoryBudgetDefined::class], $this->budgetEventTypes($categoryId));

        // Read side: the balance is back to the initial amount, nothing was spent, no transaction was recorded
        self::assertSame('1000.0000', $this->accountBalanceInProjection($accountId));
        self::assertSame('0.0000', $this->budgetSpentInProjection($categoryId));
        self::assertFalse($this->db()->fetchOne(
            'SELECT 1 FROM transactions_projection WHERE account_id = :id',
            ['id' => $accountId],
        ));
    }

    public function testAccountTransactionsListCarriesCategoryNewestFirst(): void
    {
        $accountId = $this->openAccount(1000);
        $groceries = $this->createCategory('Groceries');
        $rent = $this->createCategory('Rent');

        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $groceries, 'amount' => 10, 'description' => 'first']);
        self::assertResponseStatusCodeSame(201);
        self::mockTime($this->period.'-16 12:00:00 UTC');
        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $rent, 'amount' => '20.5']);
        self::assertResponseStatusCodeSame(201);

        $this->client->request('GET', "/accounts/$accountId/transactions");
        self::assertResponseIsSuccessful();
        $rows = $this->json();

        self::assertCount(2, $rows);
        self::assertSame($rent, $rows[0]['categoryId']);
        self::assertStringStartsWith('Rent', $rows[0]['categoryName']);
        self::assertEquals(20.5, $rows[0]['amount']);
        self::assertNull($rows[0]['description']);
        self::assertSame($groceries, $rows[1]['categoryId']);
        self::assertStringStartsWith('Groceries', $rows[1]['categoryName']);
        self::assertSame('first', $rows[1]['description']);
        self::assertSame($accountId, $rows[1]['accountId']);
    }

    public function testAccountTransactionsListIsEmptyOrNotFound(): void
    {
        $accountId = $this->openAccount(1000);

        $this->client->request('GET', "/accounts/$accountId/transactions");
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json());

        $this->client->request('GET', '/accounts/'.Uuid::v4()->toRfc4122().'/transactions');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('account-not-found', $this->json()['error']);
    }

    // ---------------------------------------------------------------------------------------------------------
    // Event store helpers: the event classes of a stream, in order

    /**
     * @return list<class-string>
     */
    private function accountEventTypes(string $accountId): array
    {
        $events = self::getContainer()->get(AccountEventStoreRepositoryInterface::class)
            ->loadEvents(AccountId::fromString($accountId));

        return self::classesOf($events);
    }

    /**
     * @return list<class-string>
     */
    private function budgetEventTypes(string $categoryId): array
    {
        $events = self::getContainer()->get(BudgetEventStoreRepositoryInterface::class)
            ->loadEvents(Period::fromString($this->period), CategoryId::fromString($categoryId));

        return self::classesOf($events);
    }

    private function transactionEventStore(): TransactionEventStoreRepositoryInterface
    {
        return self::getContainer()->get(TransactionEventStoreRepositoryInterface::class);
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

    // ---------------------------------------------------------------------------------------------------------
    // Projection helpers: the rows in PostgreSQL

    private function budgetSpentInProjection(string $categoryId): ?string
    {
        return $this->budgetRowInProjection($categoryId, $this->period)['spent_amount'] ?? null;
    }
}
