<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Integration\Support\ApiTestHelpers;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * End-to-end through the HTTP stack:
 * POST /budgets -> BudgetService -> MongoDB event store -> projection handler -> PostgreSQL category_budgets_projection,
 * GET /budgets?period= -> CategoryBudgetQueryService -> category_budgets_projection.
 * Every test uses its own random far-future period and fresh categories, so runs never collide.
 */
#[Group('integration')]
final class BudgetControllerTest extends WebTestCase
{
    use ApiTestHelpers;

    private KernelBrowser $client;
    private string $period;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->period = self::randomPeriod();
    }

    public function testDefineAndListBudget(): void
    {
        $categoryId = $this->createCategory();

        $this->post('/budgets', ['categoryId' => $categoryId, 'period' => $this->period, 'limit' => 1000]);
        self::assertResponseStatusCodeSame(201);
        self::assertResponseHeaderSame('Location', '/budgets?period='.$this->period);
        self::assertSame(['categoryId' => $categoryId, 'period' => $this->period], $this->json());

        $this->client->request('GET', '/budgets', ['period' => $this->period]);
        self::assertResponseIsSuccessful();
        self::assertEquals(
            [['categoryId' => $categoryId, 'period' => $this->period, 'limit' => 1000, 'spent' => 0,
                'remaining' => 1000, 'isExceeded' => false, 'isClosed' => false]],
            $this->json(),
        );

        // The row in category_budgets_projection, read directly, not through the API
        self::assertSame([
            'limit_amount' => '1000.0000',
            'spent_amount' => '0.0000',
            'is_exceeded' => false,
            'is_closed' => false,
            'last_sequence_number' => 1,
        ], $this->projectionRow($categoryId));
    }

    public function testListReturnsOneRowPerCategory(): void
    {
        $groceries = $this->createCategory();
        $rent = $this->createCategory();

        $this->post('/budgets', ['categoryId' => $groceries, 'period' => $this->period, 'limit' => 500.5]);
        self::assertResponseStatusCodeSame(201);
        $this->post('/budgets', ['categoryId' => $rent, 'period' => $this->period, 'limit' => '1200.25']);
        self::assertResponseStatusCodeSame(201);

        $this->client->request('GET', '/budgets', ['period' => $this->period]);
        self::assertResponseIsSuccessful();
        $limits = array_column($this->json(), 'limit', 'categoryId');
        self::assertEquals([$groceries => 500.5, $rent => 1200.25], $limits);
    }

    public function testPeriodWithoutBudgetsIsAnEmptyList(): void
    {
        $this->client->request('GET', '/budgets', ['period' => $this->period]);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json());
    }

    // Design choice (Task 6): a duplicate (categoryId, period) is 409 and the stored limit is kept
    public function testDuplicateBudgetIsAConflictAndKeepsTheLimit(): void
    {
        $categoryId = $this->createCategory();

        $this->post('/budgets', ['categoryId' => $categoryId, 'period' => $this->period, 'limit' => 1000]);
        self::assertResponseStatusCodeSame(201);

        $this->post('/budgets', ['categoryId' => $categoryId, 'period' => $this->period, 'limit' => 500]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('budget-already-defined', $this->json()['error']);

        $row = $this->projectionRow($categoryId);
        self::assertSame('1000.0000', $row['limit_amount']);
        self::assertSame(1, $row['last_sequence_number']);
    }

    public function testUnknownCategoryReturns404(): void
    {
        $unknown = Uuid::v4()->toRfc4122();

        $this->post('/budgets', ['categoryId' => $unknown, 'period' => $this->period, 'limit' => 100]);

        self::assertResponseStatusCodeSame(404);
        self::assertJsonStringEqualsJsonString(
            '{"error":"category-not-found","message":"Category not found"}',
            (string) $this->client->getResponse()->getContent(),
        );
        self::assertNull($this->projectionRow($unknown));
    }

    public function testInvalidInputIsRejectedWith400(): void
    {
        $categoryId = $this->createCategory();

        $this->post('/budgets', ['categoryId' => $categoryId, 'period' => '2026-13', 'limit' => 100]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid-input', $this->json()['error']);

        $this->post('/budgets', ['categoryId' => $categoryId, 'period' => $this->period, 'limit' => -1]);
        self::assertResponseStatusCodeSame(400);

        $this->post('/budgets', ['categoryId' => 'not-a-uuid', 'period' => $this->period, 'limit' => 100]);
        self::assertResponseStatusCodeSame(400);

        $this->post('/budgets', ['period' => $this->period, 'limit' => 100]);
        self::assertResponseStatusCodeSame(400);

        self::assertNull($this->projectionRow($categoryId), 'A rejected request writes nothing');
    }

    public function testListWithoutOrWithInvalidPeriodIsRejectedWith400(): void
    {
        $this->client->request('GET', '/budgets');
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid-period', $this->json()['error']);

        $this->client->request('GET', '/budgets', ['period' => '2026-13']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid-period', $this->json()['error']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function projectionRow(string $categoryId): ?array
    {
        return $this->budgetRowInProjection($categoryId, $this->period);
    }
}
