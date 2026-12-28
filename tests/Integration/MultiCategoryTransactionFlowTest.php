<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Integration\Support\ApiTestHelpers;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Lab 6, Task 8: the load-bearing invariants of the multi-category flow, end to end:
 * HTTP -> TransactionService -> Account + CategoryBudget (MongoDB event store) -> projections (PostgreSQL).
 *
 * Every test drives the system only through its public API and asserts only on the read side:
 * the API read endpoints (GET /accounts/{id}, GET /budgets, GET /accounts/{id}/transactions) and the
 * projection rows behind them. The event store is never read here. That a CategoryBudgetConsumptionRecorded
 * was (not) emitted is observed through the projection: every applied budget event advances the row's
 * last_sequence_number, so an unchanged sequence number means no budget event was applied.
 *
 * "Now" is pinned with mockTime() to a random far-future month: it decides the current budget period.
 */
#[Group('integration')]
final class MultiCategoryTransactionFlowTest extends WebTestCase
{
    use ApiTestHelpers;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private string $period;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->period = self::randomPeriod();
        self::mockTime($this->period.'-15 12:00:00 UTC');
    }

    public function testEachCategoryBudgetIsUpdatedOnlyByItsOwnTransactions(): void
    {
        // Arrange: one account, two categories with two distinct budgets
        $accountId = $this->openAccount(1000);
        $groceries = $this->createCategory('Groceries');
        $transport = $this->createCategory('Transport');
        $this->defineBudget($groceries, $this->period, 100);
        $this->defineBudget($transport, $this->period, 500);

        // Act: one transaction in each category, with different amounts
        $this->recordTransaction($accountId, $groceries, 30);
        $this->recordTransaction($accountId, $transport, 70);

        // Assert: each category moved by its own amount only
        $budgets = $this->budgetsByCategory();
        self::assertEquals(['limit' => 100, 'spent' => 30, 'remaining' => 70, 'isExceeded' => false], $budgets[$groceries]);
        self::assertEquals(['limit' => 500, 'spent' => 70, 'remaining' => 430, 'isExceeded' => false], $budgets[$transport]);
        // Defined + one consumption each: no event of one category reached the other's row
        self::assertSame(2, $this->budgetRowInProjection($groceries, $this->period)['last_sequence_number']);
        self::assertSame(2, $this->budgetRowInProjection($transport, $this->period)['last_sequence_number']);

        // Overspending one category flags it and still leaves the other untouched
        $this->recordTransaction($accountId, $groceries, 80);

        $budgets = $this->budgetsByCategory();
        self::assertEquals(['limit' => 100, 'spent' => 110, 'remaining' => -10, 'isExceeded' => true], $budgets[$groceries]);
        self::assertEquals(['limit' => 500, 'spent' => 70, 'remaining' => 430, 'isExceeded' => false], $budgets[$transport]);
        self::assertSame(2, $this->budgetRowInProjection($transport, $this->period)['last_sequence_number']);

        // The account was debited once per transaction, whatever the category
        self::assertEquals(820, $this->accountBalance($accountId));
        // Same mocked "now" for all three, so the list order among them is not asserted, only the categories
        $perCategory = array_count_values(array_column($this->accountTransactions($accountId), 'categoryId'));
        self::assertEquals([$groceries => 2, $transport => 1], $perCategory);
    }

    public function testOverdraftIsRejectedAndNoBudgetConsumptionIsRecorded(): void
    {
        $accountId = $this->openAccount(100);
        $categoryId = $this->createCategory();
        $this->defineBudget($categoryId, $this->period, 500);

        // Act: more than the balance, although well within the budget
        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $categoryId, 'amount' => 150]);

        // Assert: rejected with the overdraft error
        self::assertResponseStatusCodeSame(422);
        self::assertSame('insufficient-funds', $this->json()['error']);

        // Account untouched
        self::assertEquals(100, $this->accountBalance($accountId));
        self::assertSame('100.0000', $this->accountBalanceInProjection($accountId));

        // Budget untouched: no CategoryBudgetConsumptionRecorded was applied (still only the CategoryBudgetDefined)
        self::assertSame(
            ['limit_amount' => '500.0000', 'spent_amount' => '0.0000', 'is_exceeded' => false, 'is_closed' => false, 'last_sequence_number' => 1],
            $this->budgetRowInProjection($categoryId, $this->period),
        );
        self::assertEquals(0, $this->budgetsByCategory()[$categoryId]['spent']);

        // No transaction recorded
        self::assertSame([], $this->accountTransactions($accountId));
    }

    // Categories do not loosen the overdraft rule: it holds the same in a category without a budget
    public function testOverdraftIsRejectedAlsoInACategoryWithoutBudget(): void
    {
        $accountId = $this->openAccount(100);
        $categoryId = $this->createCategory();

        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $categoryId, 'amount' => 100.01]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('insufficient-funds', $this->json()['error']);
        self::assertEquals(100, $this->accountBalance($accountId));
        self::assertNull($this->budgetRowInProjection($categoryId, $this->period));
        self::assertSame([], $this->accountTransactions($accountId));
    }

    /**
     * Documented no-budget policy (TransactionService, README): a (category, period) without a budget is unlimited.
     * The transaction succeeds and the account is debited, but there is no budget movement: no budget row is
     * created or zero-filled and the response carries no budget figures.
     */
    public function testTransactionInACategoryWithoutBudgetSucceedsWithoutBudgetUpdate(): void
    {
        $accountId = $this->openAccount(1000);
        $unbudgeted = $this->createCategory('Gifts');
        $budgeted = $this->createCategory('Groceries');
        $this->defineBudget($budgeted, $this->period, 300);
        // A budget for the same category in another period does not count for the current one
        $this->defineBudget($unbudgeted, $this->otherPeriod(), 50);

        // Act
        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $unbudgeted, 'amount' => 75, 'description' => 'birthday']);

        // Assert: accepted, no budget figures in the response
        self::assertResponseStatusCodeSame(201);
        $body = $this->json();
        self::assertEquals(925, $body['accountBalance']);
        self::assertArrayNotHasKey('budgetSpent', $body);

        // The account was debited
        self::assertEquals(925, $this->accountBalance($accountId));

        // No budget row appeared for the category in the current period; other budgets are untouched
        self::assertNull($this->budgetRowInProjection($unbudgeted, $this->period));
        $budgets = $this->budgetsByCategory();
        self::assertSame([$budgeted], array_keys($budgets));
        self::assertEquals(0, $budgets[$budgeted]['spent']);
        self::assertSame('0.0000', $this->budgetRowInProjection($unbudgeted, $this->otherPeriod())['spent_amount']);

        // The transaction itself is recorded with its category
        self::assertSame(
            ['account_id' => $accountId, 'category_id' => $unbudgeted, 'amount' => '75.0000', 'description' => 'birthday'],
            $this->transactionRowInProjection($body['transactionId']),
        );
        $transactions = $this->accountTransactions($accountId);
        self::assertCount(1, $transactions);
        self::assertSame($unbudgeted, $transactions[0]['categoryId']);
        self::assertStringStartsWith('Gifts', $transactions[0]['categoryName']);
    }

    private function recordTransaction(string $accountId, string $categoryId, float $amount): void
    {
        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $categoryId, 'amount' => $amount]);
        self::assertResponseStatusCodeSame(201);
    }

    /**
     * GET /budgets?period= for the current period, keyed by categoryId.
     *
     * @return array<string, array{limit: float|int, spent: float|int, remaining: float|int, isExceeded: bool}>
     */
    private function budgetsByCategory(): array
    {
        $this->get('/budgets?period='.$this->period);
        self::assertResponseIsSuccessful();

        $budgets = [];
        foreach ($this->json() as $row) {
            $budgets[$row['categoryId']] = [
                'limit' => $row['limit'],
                'spent' => $row['spent'],
                'remaining' => $row['remaining'],
                'isExceeded' => $row['isExceeded'],
            ];
        }

        return $budgets;
    }

    private function accountBalance(string $accountId): float|int
    {
        $this->get('/accounts/'.$accountId);
        self::assertResponseIsSuccessful();

        return $this->json()['balance'];
    }

    /**
     * @return list<array<string, mixed>> newest first
     */
    private function accountTransactions(string $accountId): array
    {
        $this->get('/accounts/'.$accountId.'/transactions');
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    // The month before the current one (randomPeriod() starts at year 3000, so it is always valid)
    private function otherPeriod(): string
    {
        [$year, $month] = array_map('intval', explode('-', $this->period));

        return 1 === $month ? sprintf('%04d-12', $year - 1) : sprintf('%04d-%02d', $year, $month - 1);
    }
}
