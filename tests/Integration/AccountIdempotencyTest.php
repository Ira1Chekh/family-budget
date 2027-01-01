<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Accounts\Application\Port\Out\AccountViews;
use App\Accounts\Application\Port\Out\IdempotencyKeyStore;
use App\Accounts\Application\Services\AccountService;
use App\Accounts\Domain\Events\AccountOpened;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Domain\ValueObjects\UserId;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Idempotency-Key on account creation, end-to-end against the throwaway MongoDB + PostgreSQL
 * (bin/integration-tests.sh).
 */
#[Group('integration')]
final class AccountIdempotencyTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testRetryWithSameKeyReturnsTheSameAccountWith200(): void
    {
        $key = Uuid::v4()->toRfc4122();
        $ownerId = Uuid::v4()->toRfc4122();

        $this->create($ownerId, 100, $key);
        self::assertResponseStatusCodeSame(201);
        self::assertFalse($this->client->getResponse()->headers->has('Idempotent-Replayed'));
        $firstId = $this->json()['id'];

        // Same intent, formatted differently: still the same request
        $this->create($ownerId, 100.0, $key);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Idempotent-Replayed', 'true');
        self::assertResponseHeaderSame('Location', '/accounts/'.$firstId);
        self::assertSame($firstId, $this->json()['id']);

        // Exactly one account was opened: one projection row for the owner, one event in its stream
        $accounts = $this->views()->findByOwner(UserId::fromString($ownerId));
        self::assertCount(1, $accounts);
        self::assertSame($firstId, $accounts[0]->accountId);
        self::assertSame([AccountOpened::class], $this->eventTypes($firstId));
    }

    public function testWithoutHeaderEveryRequestOpensANewAccount(): void
    {
        $ownerId = Uuid::v4()->toRfc4122();

        $this->create($ownerId, 100);
        self::assertResponseStatusCodeSame(201);
        $this->create($ownerId, 100);
        self::assertResponseStatusCodeSame(201);

        self::assertCount(2, $this->views()->findByOwner(UserId::fromString($ownerId)));
    }

    public function testSameKeyWithDifferentPayloadIsRejected(): void
    {
        $key = Uuid::v4()->toRfc4122();
        $ownerId = Uuid::v4()->toRfc4122();

        $this->create($ownerId, 100, $key);
        self::assertResponseStatusCodeSame(201);

        $this->create($ownerId, 999, $key);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonStringEqualsJsonString(
            '{"error":"idempotency-key-reused","message":"Idempotency-Key was already used with a different request"}',
            (string) $this->client->getResponse()->getContent(),
        );
        self::assertCount(1, $this->views()->findByOwner(UserId::fromString($ownerId)));
    }

    public function testKeyOfARequestStillInProgressReturns409(): void
    {
        $key = Uuid::v4()->toRfc4122();
        $ownerId = Uuid::v4()->toRfc4122();
        // A first request has reserved the key but not finished yet
        self::assertTrue($this->keys()->reserve($key, str_repeat('0', 64)));

        $this->create($ownerId, 100, $key);

        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->views()->findByOwner(UserId::fromString($ownerId)));
    }

    public function testFailedCommandReleasesTheKey(): void
    {
        $key = Uuid::v4()->toRfc4122();
        $ownerId = Uuid::v4()->toRfc4122();
        // Over HTTP a negative amount is stopped by validation before the service, so make the command fail
        // by calling the service directly: the domain rejects a negative opening balance
        $service = self::getContainer()->get(AccountService::class);

        try {
            $service->createAccountIdempotently($key, UserId::fromString($ownerId), Money::fromString('-1'));
            self::fail('Expected the domain to reject a negative opening balance');
        } catch (\DomainException) {
        }

        self::assertNull($this->keys()->find($key), 'A failed command must not leave the key reserved');

        // The client can now retry with the same key
        $this->create($ownerId, 100, $key);
        self::assertResponseStatusCodeSame(201);
    }

    public function testBlankKeyIsRejected(): void
    {
        $this->create(Uuid::v4()->toRfc4122(), 100, '   ');

        self::assertResponseStatusCodeSame(400);
    }

    public function testOnlyOneOfConcurrentReservationsWins(): void
    {
        $key = Uuid::v4()->toRfc4122();

        // The primary key on idempotency_keys.key is the guard
        self::assertTrue($this->keys()->reserve($key, str_repeat('a', 64)));
        self::assertFalse($this->keys()->reserve($key, str_repeat('a', 64)));
    }

    private function create(string $ownerId, float|int $initialAmount, ?string $key = null): void
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_USER_ID' => $ownerId];
        if (null !== $key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }

        $this->client->request(
            'POST',
            '/accounts',
            server: $server,
            content: json_encode(['initialAmount' => $initialAmount], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return list<class-string>
     */
    private function eventTypes(string $accountId): array
    {
        return array_map(
            static fn (StoredEvent $e): string => $e->event()::class,
            self::getContainer()->get(AccountEventStoreRepositoryInterface::class)->loadEvents(AccountId::fromString($accountId)),
        );
    }

    private function views(): AccountViews
    {
        return self::getContainer()->get(AccountViews::class);
    }

    private function keys(): IdempotencyKeyStore
    {
        return self::getContainer()->get(IdempotencyKeyStore::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
