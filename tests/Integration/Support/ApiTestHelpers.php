<?php

declare(strict_types=1);

namespace App\Tests\Integration\Support;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

/**
 * Shared fixtures of the HTTP integration tests: arrange through the public API, read the projections back.
 * The using class keeps the KernelBrowser in $this->client (created in its setUp()).
 *
 * Isolation: bin/integration-tests.sh runs every suite against fresh, throwaway database containers.
 * Inside one run tests never share state: each one uses its own random far-future period, new accounts
 * and new categories (with a random name suffix, since category names are unique system-wide).
 *
 * @property KernelBrowser $client
 */
trait ApiTestHelpers
{
    private ?string $userId = null;

    // The acting user of this test: sent as X-User-Id with every request, so it owns every account opened here
    private function userId(): string
    {
        return $this->userId ??= Uuid::v4()->toRfc4122();
    }

    // ---------------------------------------------------------------------------------------------------------
    // Arrange through the public API

    private function openAccount(float $initialAmount): string
    {
        $this->post('/accounts', ['initialAmount' => $initialAmount]);
        self::assertResponseStatusCodeSame(201);

        return $this->json()['id'];
    }

    private function createCategory(string $name = 'Test category'): string
    {
        $this->post('/categories', ['name' => $name.' '.Uuid::v4()->toRfc4122()]);
        self::assertResponseStatusCodeSame(201);

        return $this->json()['id'];
    }

    private function defineBudget(string $categoryId, string $period, float $limit): void
    {
        $this->post('/budgets', ['categoryId' => $categoryId, 'period' => $period, 'limit' => $limit]);
        self::assertResponseStatusCodeSame(201);
    }

    private static function randomPeriod(): string
    {
        // Far-future years never collide with real data or other tests
        return sprintf('%04d-%02d', random_int(3000, 9999), random_int(1, 12));
    }

    // ---------------------------------------------------------------------------------------------------------
    // Projection rows in PostgreSQL

    private function accountBalanceInProjection(string $accountId): string
    {
        return (string) $this->db()->fetchOne(
            'SELECT balance FROM accounts_projection WHERE account_id = :id',
            ['id' => $accountId],
        );
    }

    /**
     * @return array{limit_amount: string, spent_amount: string, is_exceeded: bool, is_closed: bool, last_sequence_number: int}|null
     */
    private function budgetRowInProjection(string $categoryId, string $period): ?array
    {
        $row = $this->db()->fetchAssociative(
            'SELECT limit_amount, spent_amount, is_exceeded, is_closed, last_sequence_number
               FROM category_budgets_projection WHERE period = :period AND category_id = :categoryId',
            ['period' => $period, 'categoryId' => $categoryId],
        );
        if (false === $row) {
            return null;
        }
        $row['last_sequence_number'] = (int) $row['last_sequence_number'];

        return $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function transactionRowInProjection(string $transactionId): ?array
    {
        $row = $this->db()->fetchAssociative(
            'SELECT account_id, category_id, amount, description FROM transactions_projection WHERE transaction_id = :id',
            ['id' => $transactionId],
        );

        return false === $row ? null : $row;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    // ---------------------------------------------------------------------------------------------------------
    // HTTP

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $uri, array $body): void
    {
        $this->client->request('POST', $uri, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_USER_ID' => $this->userId()], content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function get(string $uri): void
    {
        $this->client->request('GET', $uri, server: ['HTTP_X_USER_ID' => $this->userId()]);
    }

    /**
     * @return array<mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
