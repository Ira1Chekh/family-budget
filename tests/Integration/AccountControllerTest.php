<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Accounts\Application\Handlers\AccountsProjectionHandler;
use App\Accounts\Application\Port\Out\AccountProjectionStore;
use App\Accounts\Application\Port\Out\AccountViews;
use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\MoneyDeposited;
use App\Accounts\Domain\Events\MoneyWithdrawn;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * End-to-end through the full HTTP stack (routing, serialisation, error mapping) of the in-process client:
 * HTTP -> AccountService -> MongoDB event store -> projection handler -> PostgreSQL projection.
 * No database mocks: bin/integration-tests.sh runs both databases in throwaway containers.
 */
#[Group('integration')]
final class AccountControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    // Sent as X-User-Id with every request
    private string $userId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->userId = Uuid::v4()->toRfc4122();
    }

    #[TestDox('createAccountAndRetrieveById')]
    public function testCreateAccountAndRetrieveById(): void
    {
        $this->post('/accounts', ['initialAmount' => 100]);
        self::assertResponseStatusCodeSame(201);
        $id = $this->json()['id'] ?? null;
        self::assertIsString($id);
        self::assertTrue(Uuid::isValid($id));

        $this->get('/accounts/'.$id);
        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertSame($id, $body['id']);
        self::assertSame([$this->userId], $body['ownerIds']);
        // Amounts travel as JSON numbers
        self::assertEquals(100, $body['balance']);

        // The row is in accounts_projection, read through the projection adapter, not through the API
        $row = $this->views()->findById(AccountId::fromString($id));
        self::assertNotNull($row);
        self::assertSame([$this->userId], $row->ownerIds);
        self::assertSame('100.0000', $row->balance);
    }

    #[TestDox('projectionUpdatedOnDepositAndWithdraw')]
    public function testProjectionUpdatedOnDepositAndWithdraw(): void
    {
        $id = $this->openAccount(100);

        // A stray accountId in the body must not redirect the operation to another account
        $this->post("/accounts/$id/deposit", ['amount' => 50, 'accountId' => Uuid::v4()->toRfc4122()]);
        self::assertResponseStatusCodeSame(204);
        $this->post("/accounts/$id/withdraw", ['amount' => 30]);
        self::assertResponseStatusCodeSame(204);

        $this->get('/accounts/'.$id);
        self::assertResponseIsSuccessful();
        self::assertEquals(120, $this->json()['balance']);

        self::assertSame(
            [AccountOpened::class, MoneyDeposited::class, MoneyWithdrawn::class],
            $this->eventTypes($id),
        );
        $events = $this->eventStore()->loadEvents(AccountId::fromString($id));
        self::assertSame('50.0000', $events[1]->event()->money()->amount());
        self::assertSame('30.0000', $events[2]->event()->money()->amount());
    }

    #[TestDox('commandHandlerDoesNotDirectlyModifyProjection')]
    public function testCommandHandlerDoesNotDirectlyModifyProjection(): void
    {
        // The real handler, wired to a store that records calls and writes nothing:
        // the event handler is now a no-op as far as the projection database is concerned
        $recorder = new class implements AccountProjectionStore {
            /** @var list<string> */
            public array $calls = [];

            public function insertNewRow(AccountId $accountId, UserId $ownerId, Money $initialBalance, \DateTimeImmutable $occurredAt, int $sequenceNumber): void
            {
                $this->calls[] = 'insertNewRow';
            }

            public function applyIfNewer(AccountId $accountId, Money $delta, int $sequenceNumber): void
            {
                $this->calls[] = 'applyIfNewer';
            }

            public function addOwner(AccountId $accountId, UserId $newOwnerId, int $sequenceNumber): void
            {
                $this->calls[] = 'addOwner';
            }
        };
        // Must happen before the request instantiates AccountService
        self::getContainer()->set(AccountsProjectionHandler::class, new AccountsProjectionHandler($recorder));

        $id = $this->openAccount(100);

        // The command itself succeeded and was stored...
        self::assertSame([AccountOpened::class], $this->eventTypes($id));
        // ...and reached the projection only through the event handler
        self::assertSame(['insertNewRow'], $recorder->calls);
        // With the handler neutralised nothing else wrote the row
        self::assertNull($this->views()->findById(AccountId::fromString($id)));
    }

    #[TestDox('withdrawExceedingBalanceReturns422')]
    public function testWithdrawExceedingBalanceReturns422(): void
    {
        $id = $this->openAccount(100);

        $this->post("/accounts/$id/withdraw", ['amount' => 200]);

        self::assertResponseStatusCodeSame(422);
        self::assertJsonStringEqualsJsonString(
            '{"error":"insufficient-funds","message":"Insufficient funds"}',
            (string) $this->client->getResponse()->getContent(),
        );

        $row = $this->views()->findById(AccountId::fromString($id));
        self::assertNotNull($row);
        self::assertSame('100.0000', $row->balance);

        self::assertSame([AccountOpened::class], $this->eventTypes($id), 'No MoneyWithdrawn must be appended');
    }

    public function testCreateReturnsLocationOfTheNewAccount(): void
    {
        $id = $this->openAccount(100);

        self::assertResponseHeaderSame('Location', '/accounts/'.$id);
    }

    public function testCreateAllowsZeroButRejectsNegativeInitialAmount(): void
    {
        $this->openAccount(0);

        $this->post('/accounts', ['initialAmount' => -1]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid-input', $this->json()['error']);
    }

    public function testNonPositiveAmountIsRejected(): void
    {
        $id = $this->openAccount(100);

        $this->post("/accounts/$id/deposit", ['amount' => 0]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid-input', $this->json()['error']);
    }

    public function testUnknownAccountReturns404Json(): void
    {
        $unknown = Uuid::v4()->toRfc4122();

        $this->post("/accounts/$unknown/deposit", ['amount' => 10]);
        self::assertResponseStatusCodeSame(404);
        self::assertJsonStringEqualsJsonString('{"error":"account-not-found","message":"Account not found"}', (string) $this->client->getResponse()->getContent());

        $this->get("/accounts/$unknown");
        self::assertResponseStatusCodeSame(404);
        self::assertJsonStringEqualsJsonString('{"error":"account-not-found","message":"Account not found"}', (string) $this->client->getResponse()->getContent());
    }

    public function testNonUuidIdDoesNotMatchRoute(): void
    {
        $this->post('/accounts/not-a-uuid/deposit', ['amount' => 10]);

        self::assertResponseStatusCodeSame(404);
    }

    private function openAccount(float $initialAmount): string
    {
        $this->post('/accounts', ['initialAmount' => $initialAmount]);
        self::assertResponseStatusCodeSame(201);

        return $this->json()['id'];
    }

    /**
     * @return list<class-string>
     */
    private function eventTypes(string $accountId): array
    {
        return array_map(
            static fn (StoredEvent $e): string => $e->event()::class,
            $this->eventStore()->loadEvents(AccountId::fromString($accountId)),
        );
    }

    private function eventStore(): AccountEventStoreRepositoryInterface
    {
        return self::getContainer()->get(AccountEventStoreRepositoryInterface::class);
    }

    private function views(): AccountViews
    {
        return self::getContainer()->get(AccountViews::class);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $uri, array $body): void
    {
        $this->client->request('POST', $uri, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_USER_ID' => $this->userId], content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function get(string $uri): void
    {
        $this->client->request('GET', $uri, server: ['HTTP_X_USER_ID' => $this->userId]);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
