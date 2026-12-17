<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\MoneyWithdrawn;
use App\Accounts\Domain\Events\WithdrawalCompensated;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\Accounts\Domain\ValueObjects\AccountId;
use App\Budgets\Domain\Entities\Budget;
use App\Budgets\Domain\Events\BudgetConsumptionRecorded;
use App\Budgets\Domain\Events\BudgetDefined;
use App\Budgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\Budgets\Domain\ValueObjects\BudgetId;
use App\Budgets\Domain\ValueObjects\Period;
use App\Budgets\Infrastructure\Persistence\Repository\BudgetEventStoreRepository;
use App\Shared\Domain\Event\StoredEvent;
use App\Transactions\Domain\Events\TransactionRecorded;
use App\Transactions\Domain\Repository\TransactionEventStoreRepositoryInterface;
use App\Transactions\Domain\ValueObjects\TransactionId;
use Doctrine\DBAL\Connection;
use Doctrine\ODM\MongoDB\DocumentManager;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

/**
 * Acceptance tests for POST /transactions, end-to-end through the HTTP stack:
 * HTTP -> TransactionService -> account + budget + transaction event streams (MongoDB)
 *      -> projection handlers -> accounts_projection, budgets_projection, transactions_projection (PostgreSQL).
 *
 * "Now" is pinned with mockTime() to a random far-future month: the service picks the budget of the current
 * period, so every test gets its own fresh budget and runs never collide (same idea as BudgetControllerTest).
 */
#[Group('integration')]
final class TransactionControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private string $period;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        // TransactionService reads "now" from the clock service, which follows this mocked global clock
        $this->period = sprintf('%04d-%02d', random_int(3000, 9999), random_int(1, 12));
        self::mockTime($this->period.'-15 12:00:00 UTC');
    }

    public function testSuccessfulTransactionUpdatesBothAggregatesAndProjections(): void
    {
        // Arrange: an account with 1000 and a budget of 500 for the current (mocked) period
        $accountId = $this->openAccount(1000);
        $this->defineBudget(500);

        // Act
        $this->post('/transactions', ['accountId' => $accountId, 'amount' => 50.00, 'reference' => 'groceries']);

        // Assert: the response carries the new transaction id and both updated figures
        self::assertResponseStatusCodeSame(201);
        $body = $this->json();
        self::assertTrue(Uuid::isValid($body['transactionId']));
        self::assertEquals(950, $body['accountBalance']);
        self::assertEquals(50, $body['budgetSpent']);

        // Event streams (source of truth): each aggregate got its own new event in its own stream
        self::assertSame([AccountOpened::class, MoneyWithdrawn::class], $this->accountEventTypes($accountId));
        self::assertSame([BudgetDefined::class, BudgetConsumptionRecorded::class], $this->budgetEventTypes());

        $transactionEvents = $this->transactionEventStore()->loadEvents(TransactionId::fromString($body['transactionId']));
        self::assertCount(1, $transactionEvents);
        $recorded = $transactionEvents[0]->event();
        self::assertInstanceOf(TransactionRecorded::class, $recorded);
        self::assertSame($accountId, $recorded->accountId()->toString());
        self::assertSame('50.0000', $recorded->amount()->amount());
        self::assertSame('groceries', $recorded->reference());

        // Projections (read side), read straight from PostgreSQL, not through the API
        self::assertSame('950.0000', $this->accountBalanceInProjection($accountId));
        self::assertSame('50.0000', $this->budgetSpentInProjection());
        self::assertSame(
            ['account_id' => $accountId, 'amount' => '50.0000', 'reference' => 'groceries'],
            $this->transactionRowInProjection($body['transactionId']),
        );
    }

    public function testInsufficientBalanceRejectsTransactionWithoutChanges(): void
    {
        $accountId = $this->openAccount(100);
        $this->defineBudget(500);

        $this->post('/transactions', ['accountId' => $accountId, 'amount' => 150.00, 'reference' => 'groceries']);

        self::assertResponseStatusCodeSame(422);
        $body = $this->json();
        self::assertEquals('insufficient-funds', $body['error']);

        self::assertSame([AccountOpened::class], $this->accountEventTypes($accountId));
        self::assertSame([BudgetDefined::class], $this->budgetEventTypes());

        self::assertSame('100.0000', $this->accountBalanceInProjection($accountId));
        self::assertSame('0.0000', $this->budgetSpentInProjection());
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

            public function saveEvents(BudgetId $budgetId, array $newEvents, int $expectedVersion): array
            {
                if ($this->failOnSave) {
                    throw new \RuntimeException('Mongo is down');
                }

                return $this->inner->saveEvents($budgetId, $newEvents, $expectedVersion);
            }

            public function loadEvents(Period $period): array
            {
                return $this->inner->loadEvents($period);
            }

            public function findByPeriod(Period $period): ?Budget
            {
                return $this->inner->findByPeriod($period);
            }
        };
        // Swap BEFORE the first request: a service the container has already created cannot be replaced.
        // Swap the concrete service id, not the interface: the compiled container resolves the alias to this id,
        // so BudgetService and TransactionService both receive the decorator. The swap survives the requests
        // below because setUp() disables the kernel reboot between requests
        self::getContainer()->set(BudgetEventStoreRepository::class, $failingBudgetStore);

        // Arrange: the budget is really stored (the decorator still passes writes through)
        $accountId = $this->openAccount(1000);
        $this->defineBudget(500);

        // From now on the budget write fails
        $failingBudgetStore->failOnSave = true;

        // Act
        $this->post('/transactions', ['accountId' => $accountId, 'amount' => 50.00, 'reference' => 'groceries']);

        // Assert: the request failed with 503 and the structured error
        self::assertResponseStatusCodeSame(503);
        self::assertSame('transaction-compensated', $this->json()['error']);

        // The withdrawal was stored and then reversed by a compensating event; the budget stream is untouched
        self::assertSame(
            [AccountOpened::class, MoneyWithdrawn::class, WithdrawalCompensated::class],
            $this->accountEventTypes($accountId),
        );
        self::assertSame([BudgetDefined::class], $this->budgetEventTypes());

        // Read side: the balance is back to the initial amount, nothing was spent, no transaction was recorded
        self::assertSame('1000.0000', $this->accountBalanceInProjection($accountId));
        self::assertSame('0.0000', $this->budgetSpentInProjection());
        self::assertFalse($this->db()->fetchOne(
            'SELECT 1 FROM transactions_projection WHERE account_id = :id',
            ['id' => $accountId],
        ));
    }

    // ---------------------------------------------------------------------------------------------------------
    // Arrange helpers

    private function openAccount(float $initialAmount): string
    {
        $this->post('/accounts', ['ownerId' => Uuid::v4()->toRfc4122(), 'initialAmount' => $initialAmount]);
        self::assertResponseStatusCodeSame(201);

        return $this->json()['id'];
    }

    private function defineBudget(float $limitAmount): void
    {
        $this->post('/budgets', ['period' => $this->period, 'limitAmount' => $limitAmount]);
        self::assertResponseStatusCodeSame(201);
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
    private function budgetEventTypes(): array
    {
        $events = self::getContainer()->get(BudgetEventStoreRepositoryInterface::class)
            ->loadEvents(Period::fromString($this->period));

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

    private function accountBalanceInProjection(string $accountId): string
    {
        return (string) $this->db()->fetchOne(
            'SELECT balance FROM accounts_projection WHERE account_id = :id',
            ['id' => $accountId],
        );
    }

    private function budgetSpentInProjection(): string
    {
        return (string) $this->db()->fetchOne(
            'SELECT spent_amount FROM budgets_projection WHERE period = :period',
            ['period' => $this->period],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function transactionRowInProjection(string $transactionId): ?array
    {
        $row = $this->db()->fetchAssociative(
            'SELECT account_id, amount, reference FROM transactions_projection WHERE transaction_id = :id',
            ['id' => $transactionId],
        );

        return false === $row ? null : $row;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    // ---------------------------------------------------------------------------------------------------------
    // HTTP helpers

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $uri, array $body): void
    {
        $this->client->request('POST', $uri, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
