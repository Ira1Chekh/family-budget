<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\CategoryBudgets\Domain\Events\BudgetPeriodClosed;
use App\CategoryBudgets\Domain\Events\BudgetRolledOver;
use App\CategoryBudgets\Domain\Events\CarryOverApplied;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\CategoryBudgets\Infrastructure\Persistence\Repository\BudgetEventStoreRepository;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Tests\Integration\Support\ApiTestHelpers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Lab 7, Task 8: the November -> December transition, end to end:
 * HTTP -> application services -> event store (MongoDB) -> projections (PostgreSQL).
 *
 * The clock is mocked: it starts in November of a random far-future year and is moved to December before the close.
 * The retry after a mid-loop crash is not covered here: it needs a failing repository, so it belongs to a unit test
 * of CloseBudgetPeriodService.
 */
#[Group('integration')]
final class ClosePeriodFlowTest extends WebTestCase
{
    use ApiTestHelpers;
    use ClockSensitiveTrait;

    private KernelBrowser $client;
    private string $november;
    private string $december;
    private string $january;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $year = random_int(3000, 9998);
        $this->november = $year.'-11';
        $this->december = $year.'-12';
        $this->january = ($year + 1).'-01';
        self::mockTime($this->november.'-15 12:00:00 UTC');
    }

    public function testUnspentMoneyIsCarriedOverAndNovemberIsPreserved(): void
    {
        $accountId = $this->openAccount(2000);
        $groceries = $this->createCategory('Groceries');
        $this->defineBudget($groceries, $this->november, 500);
        $this->spend($accountId, $groceries, 400);

        $this->moveToDecember();
        $result = $this->closePeriod($this->november);

        self::assertSame('closed', $result['outcome']);
        self::assertSame($this->november, $result['period']);
        self::assertSame($this->december, $result['nextPeriod']);
        self::assertSame([$groceries], $result['closed']);
        self::assertEquals([$groceries => 100], $result['rolledOver']);

        $this->assertBudget($groceries, $this->november, limit: 500, spent: 400, isClosed: true);
        $this->assertBudget($groceries, $this->december, limit: 600, spent: 0, isClosed: false);

        // The transfer is recorded on both sides
        self::assertSame(
            [CategoryBudgetDefined::class, CategoryBudgetConsumptionRecorded::class, BudgetPeriodClosed::class, BudgetRolledOver::class],
            $this->eventClasses($groceries, $this->november),
        );
        self::assertSame(
            [CategoryBudgetDefined::class, CarryOverApplied::class],
            $this->eventClasses($groceries, $this->december),
        );

        // December spending is checked against 600, not against the base 500
        $this->spend($accountId, $groceries, 550);
        $this->assertBudget($groceries, $this->december, limit: 600, spent: 550, isClosed: false);
        self::assertFalse($this->budgetRowInProjection($groceries, $this->december)['is_exceeded']);
        $this->assertBudget($groceries, $this->november, limit: 500, spent: 400, isClosed: true);
    }

    #[DataProvider('spendingWithoutLeftover')]
    public function testWithoutLeftoverDecemberStartsAtTheBaseLimit(float $spent): void
    {
        $accountId = $this->openAccount(2000);
        $groceries = $this->createCategory('Groceries');
        $this->defineBudget($groceries, $this->november, 500);
        $this->spend($accountId, $groceries, $spent);

        $this->moveToDecember();
        $result = $this->closePeriod($this->november);

        self::assertSame([$groceries], $result['closed']);
        self::assertSame([], $result['rolledOver']);
        $this->assertBudget($groceries, $this->november, limit: 500, spent: $spent, isClosed: true);
        $this->assertBudget($groceries, $this->december, limit: 500, spent: 0, isClosed: false);
        self::assertSame([CategoryBudgetDefined::class], $this->eventClasses($groceries, $this->december));
        self::assertNotContains(BudgetRolledOver::class, $this->eventClasses($groceries, $this->november));
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function spendingWithoutLeftover(): iterable
    {
        yield 'spent equals the limit' => [500.0];
        yield 'overspend, no penalty' => [550.0];
    }

    public function testRefundBeforeTheCloseIncreasesTheCarryOver(): void
    {
        $accountId = $this->openAccount(1000);
        $groceries = $this->createCategory('Groceries');
        $this->defineBudget($groceries, $this->november, 500);
        $transactionId = $this->spend($accountId, $groceries, 400);

        $this->refund($transactionId, 50);
        self::assertResponseIsSuccessful();

        $this->assertBudget($groceries, $this->november, limit: 500, spent: 350, isClosed: false);
        self::assertSame('650.0000', $this->accountBalanceInProjection($accountId));

        $this->moveToDecember();
        $result = $this->closePeriod($this->november);

        self::assertEquals([$groceries => 150], $result['rolledOver']);
        $this->assertBudget($groceries, $this->november, limit: 500, spent: 350, isClosed: true);
        $this->assertBudget($groceries, $this->december, limit: 650, spent: 0, isClosed: false);
    }

    // The second case is larger than December's spending: December stops at zero, the account still gets everything
    #[DataProvider('lateRefunds')]
    public function testLateRefundIsRecordedInDecemberAndNovemberIsUntouched(float $refund, float $decemberSpent, string $balance): void
    {
        [$accountId, $groceries, $transactionId] = $this->closedNovemberWithDecemberSpending();
        $novemberEvents = $this->eventClasses($groceries, $this->november);

        $this->refund($transactionId, $refund);

        self::assertResponseIsSuccessful();
        $this->assertBudget($groceries, $this->november, limit: 500, spent: 400, isClosed: true);
        self::assertSame($novemberEvents, $this->eventClasses($groceries, $this->november));
        $this->assertBudget($groceries, $this->december, limit: 600, spent: $decemberSpent, isClosed: false);
        self::assertSame($balance, $this->accountBalanceInProjection($accountId));
    }

    /**
     * @return iterable<string, array{float, float, string}>
     */
    public static function lateRefunds(): iterable
    {
        // Balance before the refund: 1000 - 400 - 80 = 520
        yield 'smaller than the December spending' => [50.0, 30.0, '570.0000'];
        yield 'larger than the December spending' => [200.0, 0.0, '720.0000'];
    }

    public function testLateRefundLargerThanTheNovemberSpendingIsRejected(): void
    {
        [$accountId, $groceries, $transactionId] = $this->closedNovemberWithDecemberSpending();

        $this->refund($transactionId, 401);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('refund-exceeds-spending', $this->json()['error']);
        $this->assertBudget($groceries, $this->november, limit: 500, spent: 400, isClosed: true);
        $this->assertBudget($groceries, $this->december, limit: 600, spent: 80, isClosed: false);
        self::assertSame('520.0000', $this->accountBalanceInProjection($accountId));
    }

    public function testClosingTwiceChangesNothing(): void
    {
        $accountId = $this->openAccount(1000);
        $groceries = $this->createCategory('Groceries');
        $transport = $this->createCategory('Transport');
        $this->defineBudget($groceries, $this->november, 500);
        $this->defineBudget($transport, $this->november, 200);
        $this->spend($accountId, $groceries, 400);

        $this->moveToDecember();
        $first = $this->closePeriod($this->november);
        self::assertEqualsCanonicalizing([$groceries, $transport], $first['closed']);
        self::assertEquals(100, $first['rolledOver'][$groceries]);
        self::assertEquals(200, $first['rolledOver'][$transport]);
        $before = $this->snapshot($groceries, $transport);

        $second = $this->closePeriod($this->november);

        self::assertSame('already closed', $second['outcome']);
        self::assertSame([], $second['closed']);
        self::assertSame([], $second['rolledOver']);
        self::assertEqualsCanonicalizing([$groceries, $transport], $second['alreadyClosed']);
        self::assertSame($before, $this->snapshot($groceries, $transport));
        $this->assertBudget($groceries, $this->december, limit: 600, spent: 0, isClosed: false);
        $this->assertBudget($transport, $this->december, limit: 400, spent: 0, isClosed: false);
    }

    public function testCarryOverIsAddedToAnExistingDecemberBudget(): void
    {
        $accountId = $this->openAccount(1000);
        $groceries = $this->createCategory('Groceries');
        $this->defineBudget($groceries, $this->november, 500);
        $this->defineBudget($groceries, $this->december, 300);
        $this->spend($accountId, $groceries, 400);

        $this->moveToDecember();
        $this->closePeriod($this->november);

        $this->assertBudget($groceries, $this->december, limit: 400, spent: 0, isClosed: false);
    }

    // January opens at the base 500, not at December's 600: 500 + (600 - 450) = 650
    public function testChainedClosesDoNotCompoundTheBaseLimit(): void
    {
        $accountId = $this->openAccount(1000);
        $groceries = $this->createCategory('Groceries');
        $this->defineBudget($groceries, $this->november, 500);
        $this->spend($accountId, $groceries, 400);

        $this->moveToDecember();
        $this->closePeriod($this->november);
        $this->spend($accountId, $groceries, 450);

        self::mockTime($this->january.'-01 09:00:00 UTC');
        $result = $this->closePeriod($this->december);

        self::assertSame($this->january, $result['nextPeriod']);
        $this->assertBudget($groceries, $this->december, limit: 600, spent: 450, isClosed: true);
        $this->assertBudget($groceries, $this->january, limit: 650, spent: 0, isClosed: false);
    }

    // Closing does not block spending (see CloseBudgetPeriodService): the projection must keep up with the events
    // that follow BudgetRolledOver, otherwise the account is debited but the transaction is not recorded
    public function testSpendingAfterAnEarlyCloseIsStillRecorded(): void
    {
        $accountId = $this->openAccount(1000);
        $groceries = $this->createCategory('Groceries');
        $this->defineBudget($groceries, $this->november, 500);
        $this->spend($accountId, $groceries, 400);

        // Still November
        $this->closePeriod($this->november);
        $transactionId = $this->spend($accountId, $groceries, 30);

        $this->assertBudget($groceries, $this->november, limit: 500, spent: 430, isClosed: true);
        self::assertSame('570.0000', $this->accountBalanceInProjection($accountId));
        self::assertNotNull($this->transactionRowInProjection($transactionId));
        self::assertSame(
            \count($this->eventClasses($groceries, $this->november)),
            $this->budgetRowInProjection($groceries, $this->november)['last_sequence_number'],
        );
    }

    public function testPeriodWithoutBudgetsHasNothingToClose(): void
    {
        $result = $this->closePeriod($this->november);

        self::assertSame('nothing to close', $result['outcome']);
        self::assertSame([], $result['closed']);
        self::assertSame([], $result['alreadyClosed']);
    }

    /**
     * November: limit 500, spent 400, closed. December: limit 600, spent 80. Account balance: 520.
     *
     * @return array{string, string, string} account id, category id, id of the November transaction
     */
    private function closedNovemberWithDecemberSpending(): array
    {
        $accountId = $this->openAccount(1000);
        $groceries = $this->createCategory('Groceries');
        $this->defineBudget($groceries, $this->november, 500);
        $transactionId = $this->spend($accountId, $groceries, 400);

        $this->moveToDecember();
        $this->closePeriod($this->november);
        $this->spend($accountId, $groceries, 80);

        return [$accountId, $groceries, $transactionId];
    }

    private function moveToDecember(): void
    {
        self::mockTime($this->december.'-05 12:00:00 UTC');
    }

    // Returns the transaction id
    private function spend(string $accountId, string $categoryId, float $amount): string
    {
        $this->post('/transactions', ['accountId' => $accountId, 'categoryId' => $categoryId, 'amount' => $amount]);
        self::assertResponseStatusCodeSame(201);

        return $this->json()['transactionId'];
    }

    private function refund(string $transactionId, float $amount): void
    {
        $this->post('/budgets/refund', ['transactionId' => $transactionId, 'amount' => $amount]);
    }

    /**
     * @return array<string, mixed>
     */
    private function closePeriod(string $period): array
    {
        $this->post('/budgets/close-period', ['period' => $period]);
        self::assertResponseStatusCodeSame(200);

        return $this->json();
    }

    // Checked through GET /budgets, i.e. what a client sees
    private function assertBudget(string $categoryId, string $period, float $limit, float $spent, bool $isClosed): void
    {
        $this->get('/budgets?period='.$period);
        self::assertResponseIsSuccessful();
        $budgets = array_column($this->json(), null, 'categoryId');

        self::assertArrayHasKey($categoryId, $budgets, 'No budget in '.$period);
        self::assertEquals(
            ['limit' => $limit, 'spent' => $spent, 'isClosed' => $isClosed],
            array_intersect_key($budgets[$categoryId], ['limit' => 0, 'spent' => 0, 'isClosed' => 0]),
            'Budget of '.$period,
        );
    }

    /**
     * Events and projection rows of the given categories in November and December.
     *
     * @return array<string, mixed>
     */
    private function snapshot(string ...$categoryIds): array
    {
        $snapshot = [];
        foreach ($categoryIds as $categoryId) {
            foreach ([$this->november, $this->december] as $period) {
                $snapshot[$categoryId.' '.$period] = [
                    'events' => $this->eventClasses($categoryId, $period),
                    'row' => $this->budgetRowInProjection($categoryId, $period),
                ];
            }
        }

        return $snapshot;
    }

    /**
     * @return list<class-string>
     */
    private function eventClasses(string $categoryId, string $period): array
    {
        return array_map(
            static fn (StoredEvent $stored): string => $stored->event()::class,
            self::getContainer()->get(BudgetEventStoreRepository::class)
                ->loadEvents(Period::fromString($period), CategoryId::fromString($categoryId)),
        );
    }
}
