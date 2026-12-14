<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * End-to-end through the HTTP stack:
 * POST /budgets -> BudgetService -> MongoDB event store -> projection handler -> PostgreSQL budgets_projection,
 * GET /budgets/{period} -> BudgetQueryService -> budgets_projection.
 * Every test uses its own random far-future period, so runs never collide.
 * Covers T07: both endpoints, the response shapes and the projection row behind them.
 */
#[Group('integration')]
final class BudgetControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testDefineAndReadBudget(): void
    {
        $period = self::randomPeriod();

        $this->post('/budgets', ['period' => $period, 'limitAmount' => 1000]);
        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Location', '/budgets/'.$period);
        $body = $this->json();
        self::assertSame($period, $body['period']);
        self::assertIsString($body['budgetId']);

        $this->client->request('GET', '/budgets/'.$period);
        self::assertResponseIsSuccessful();
        self::assertEquals(
            ['period' => $period, 'limitAmount' => 1000, 'amountSpent' => 0, 'isExceeded' => false],
            $this->json(),
        );

        // The row in budgets_projection, read directly, not through the API
        self::assertSame([
            'budget_id' => $body['budgetId'],
            'limit_amount' => '1000.0000',
            'spent_amount' => '0.0000',
            'is_exceeded' => false,
            'last_sequence_number' => 1,
        ], $this->projectionRow($period));
    }

    // Design choice (Lab 4 Q4): a duplicate POST redefines the budget, same budgetId, 201
    public function testSecondPostRedefinesTheSameBudget(): void
    {
        $period = self::randomPeriod();

        $this->post('/budgets', ['period' => $period, 'limitAmount' => 1000]);
        self::assertResponseStatusCodeSame(201);
        $budgetId = $this->json()['budgetId'];

        $this->post('/budgets', ['period' => $period, 'limitAmount' => 500.5]);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($budgetId, $this->json()['budgetId']);

        $this->client->request('GET', '/budgets/'.$period);
        self::assertEquals(500.5, $this->json()['limitAmount']);

        $row = $this->projectionRow($period);
        self::assertSame($budgetId, $row['budget_id']);
        self::assertSame('500.5000', $row['limit_amount']);
        self::assertSame(2, $row['last_sequence_number']);
    }

    public function testInvalidInputIsRejected(): void
    {
        $this->post('/budgets', ['period' => '2026-13', 'limitAmount' => 100]);
        self::assertResponseStatusCodeSame(422);

        $period = self::randomPeriod();
        $this->post('/budgets', ['period' => $period, 'limitAmount' => -1]);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->projectionRow($period), 'A rejected request writes nothing');

        $this->client->request('GET', '/budgets/2026-13');
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid-period', $this->json()['error']);
    }

    public function testUnknownPeriodReturns404Json(): void
    {
        $this->client->request('GET', '/budgets/'.self::randomPeriod());

        self::assertResponseStatusCodeSame(404);
        self::assertJsonStringEqualsJsonString(
            '{"error":"budget-not-found","message":"Budget not found"}',
            (string) $this->client->getResponse()->getContent(),
        );
    }

    private static function randomPeriod(): string
    {
        return sprintf('%04d-%02d', random_int(3000, 9999), random_int(1, 12));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function projectionRow(string $period): ?array
    {
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT budget_id, limit_amount, spent_amount, is_exceeded, last_sequence_number
               FROM budgets_projection WHERE period = :period',
            ['period' => $period],
        );
        if (false === $row) {
            return null;
        }
        $row['last_sequence_number'] = (int) $row['last_sequence_number'];

        return $row;
    }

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
