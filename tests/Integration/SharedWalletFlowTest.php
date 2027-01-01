<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Events\AccountShared;
use App\Accounts\Domain\Events\MoneyDeposited;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Events\CategoryBudgetExceeded;
use App\CategoryBudgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Tests\Integration\Support\ApiTestHelpers;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

/**
 * Shared wallet, end-to-end through the HTTP stack: user1 opens an account and shares it with user2.
 * Covers the permission gate (403 for a command, 404 for a view), the idempotent share, the per-user account
 * list and the family-wide budget. A user is just an id: there is no registration.
 */
#[Group('integration')]
final class SharedWalletFlowTest extends WebTestCase
{
    use ApiTestHelpers;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private string $period;
    private string $user1;
    private string $user2;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->period = self::randomPeriod();
        self::mockTime($this->period.'-15 12:00:00 UTC');

        $this->user1 = Uuid::v4()->toRfc4122();
        $this->user2 = Uuid::v4()->toRfc4122();
        $this->actAs($this->user1);
    }

    public function testNonOwnerIsRefusedAndOwnerSucceeds(): void
    {
        $accountId = $this->openAccount(1000);
        $categoryId = $this->createCategory();

        // Commands of a non-owner: 403
        $this->actAs($this->user2);
        $commands = [
            '/transactions' => ['accountId' => $accountId, 'categoryId' => $categoryId, 'amount' => 50],
            "/accounts/$accountId/deposit" => ['amount' => 50],
            "/accounts/$accountId/withdraw" => ['amount' => 50],
            // user2 must not be able to let themselves in
            "/accounts/$accountId/share" => ['newOwnerId' => $this->user2],
        ];
        foreach ($commands as $uri => $body) {
            $this->post($uri, $body);
            self::assertResponseStatusCodeSame(403, $uri);
            self::assertSame('account-access-denied', $this->json()['error']);
        }

        // Views of a non-owner: 404, so the existence of the account does not leak
        foreach (["/accounts/$accountId", "/accounts/$accountId/transactions"] as $uri) {
            $this->get($uri);
            self::assertResponseStatusCodeSame(404, $uri);
            self::assertSame('account-not-found', $this->json()['error']);
        }
        self::assertSame([], $this->listedAccountIds());

        // Nothing was written by the refused commands
        self::assertSame([AccountOpened::class], $this->accountEventTypes($accountId));

        // The same operations are open to the owner
        $this->actAs($this->user1);
        $this->recordTransaction($accountId, $categoryId, 50);
        $this->get("/accounts/$accountId");
        self::assertResponseIsSuccessful();
        self::assertEquals(950, $this->json()['balance']);
    }

    public function testSharedAccountIsUsableAndListedForBothUsers(): void
    {
        $accountId = $this->openAccount(1000);
        $categoryId = $this->createCategory();
        // Not shared: must stay visible to user1 only
        $privateAccountId = $this->openAccount(10);

        $this->share($accountId, $this->user2);

        $this->actAs($this->user2);
        $this->recordTransaction($accountId, $categoryId, 50);
        self::assertSame([$accountId], $this->listedAccountIds());
        $this->assertOwners($accountId, [$this->user1, $this->user2]);

        $this->actAs($this->user1);
        self::assertEqualsCanonicalizing([$accountId, $privateAccountId], $this->listedAccountIds());
        $this->assertOwners($accountId, [$this->user1, $this->user2]);

        // user1 sees the spending of user2
        $this->get("/accounts/$accountId/transactions");
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->json());
        self::assertSame('950.0000', $this->accountBalanceInProjection($accountId));
    }

    public function testSharingWithTheSameUserTwiceChangesNothing(): void
    {
        $accountId = $this->openAccount(1000);

        $this->share($accountId, $this->user2);
        $this->share($accountId, $this->user2);
        // The first owner is already an owner too
        $this->share($accountId, $this->user1);

        self::assertSame([AccountOpened::class, AccountShared::class], $this->accountEventTypes($accountId));
        $this->assertOwners($accountId, [$this->user1, $this->user2]);

        // The projection did not get out of step with the stream: the next event is still applied
        $this->actAs($this->user2);
        self::assertSame([$accountId], $this->listedAccountIds());
        $this->post("/accounts/$accountId/deposit", ['amount' => 5]);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(
            [AccountOpened::class, AccountShared::class, MoneyDeposited::class],
            $this->accountEventTypes($accountId),
        );
        self::assertSame('1005.0000', $this->accountBalanceInProjection($accountId));
    }

    public function testBudgetCountsTheSpendingOfBothOwners(): void
    {
        $accountId = $this->openAccount(1000);
        $categoryId = $this->createCategory();
        $this->defineBudget($categoryId, $this->period, 100);
        $this->share($accountId, $this->user2);

        $this->recordTransaction($accountId, $categoryId, 70);
        self::assertEquals(70, $this->json()['budgetSpent']);

        // One budget for the family: 70 of user1 + 50 of user2 exceeds the limit of 100
        $this->actAs($this->user2);
        $this->recordTransaction($accountId, $categoryId, 50);
        self::assertEquals(120, $this->json()['budgetSpent']);
        self::assertEquals(880, $this->json()['accountBalance']);

        self::assertSame(
            [
                CategoryBudgetDefined::class,
                CategoryBudgetConsumptionRecorded::class,
                CategoryBudgetConsumptionRecorded::class,
                CategoryBudgetExceeded::class,
            ],
            self::classesOf(self::getContainer()->get(BudgetEventStoreRepositoryInterface::class)
                ->loadEvents(Period::fromString($this->period), CategoryId::fromString($categoryId))),
        );

        // Budgets are not filtered by owner: both owners and a stranger to the account see the same figures
        foreach ([$this->user1, $this->user2, Uuid::v4()->toRfc4122()] as $user) {
            $this->actAs($user);
            $this->get('/budgets?period='.$this->period);
            self::assertResponseIsSuccessful();
            $budgets = array_column($this->json(), null, 'categoryId');
            self::assertArrayHasKey($categoryId, $budgets);
            self::assertEquals(100, $budgets[$categoryId]['limit']);
            self::assertEquals(120, $budgets[$categoryId]['spent']);
            self::assertTrue($budgets[$categoryId]['isExceeded']);
        }
    }

    // All following requests carry this user in X-User-Id
    private function actAs(string $userId): void
    {
        $this->userId = $userId;
    }

    private function share(string $accountId, string $newOwnerId): void
    {
        $this->post("/accounts/$accountId/share", ['newOwnerId' => $newOwnerId]);
        self::assertResponseStatusCodeSame(204);
    }

    private function recordTransaction(string $accountId, string $categoryId, float $amount): void
    {
        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $categoryId, 'amount' => $amount]);
        self::assertResponseStatusCodeSame(201);
    }

    /**
     * @return list<string>
     */
    private function listedAccountIds(): array
    {
        $this->get('/accounts');
        self::assertResponseIsSuccessful();

        return array_column($this->json(), 'id');
    }

    /**
     * @param list<string> $expected
     */
    private function assertOwners(string $accountId, array $expected): void
    {
        $this->get("/accounts/$accountId");
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing($expected, $this->json()['ownerIds']);
    }

    /**
     * @return list<class-string>
     */
    private function accountEventTypes(string $accountId): array
    {
        return self::classesOf(self::getContainer()->get(AccountEventStoreRepositoryInterface::class)
            ->loadEvents(AccountId::fromString($accountId)));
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
