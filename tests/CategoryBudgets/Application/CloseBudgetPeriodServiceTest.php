<?php

declare(strict_types=1);

namespace App\Tests\CategoryBudgets\Application;

use App\CategoryBudgets\Application\Handlers\CategoryBudgetsProjectionHandler;
use App\CategoryBudgets\Application\Port\Out\CategoryBudgetProjectionStore;
use App\CategoryBudgets\Application\Services\CloseBudgetPeriodService;
use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Events\BudgetPeriodClosed;
use App\CategoryBudgets\Domain\Events\BudgetRolledOver;
use App\CategoryBudgets\Domain\Events\CarryOverApplied;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Crash safety and idempotency of the close, without databases. The event store is an in-memory fake, not a mock:
 * a retry has to see what the failed run managed to save. The full HTTP flow is covered by ClosePeriodFlowTest.
 */
final class CloseBudgetPeriodServiceTest extends TestCase
{
    private InMemoryBudgetEventStore $store;
    private CloseBudgetPeriodService $service;
    private Period $november;
    private Period $december;
    private CategoryId $groceries;
    private CategoryId $transport;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->store = new InMemoryBudgetEventStore();
        $this->service = new CloseBudgetPeriodService(
            $this->store,
            new CategoryBudgetsProjectionHandler($this->createStub(CategoryBudgetProjectionStore::class)),
        );
        $this->november = new Period(2026, 11);
        $this->december = new Period(2026, 12);
        $this->groceries = CategoryId::generate();
        $this->transport = CategoryId::generate();
        $this->now = new \DateTimeImmutable('2026-12-01 09:00:00 UTC');

        // Closed in this order: groceries (leftover 100), then transport (leftover 50)
        $this->givenNovemberBudget($this->groceries, limit: '500', spent: '400');
        $this->givenNovemberBudget($this->transport, limit: '200', spent: '150');
    }

    /**
     * A close of two categories makes four saves; whichever of them fails, the retry ends in the same state
     * as a close that never failed.
     *
     * @param list<string> $closedByRetry
     * @param list<string> $skippedByRetry
     */
    #[DataProvider('crashPoints')]
    public function testRetryAfterACrashFinishesTheCloseWithoutDoublingTheCarryOver(
        int $failingSave,
        array $closedByRetry,
        array $skippedByRetry,
    ): void {
        $this->store->failOnSave($failingSave);
        try {
            $this->service->handle($this->november, $this->now);
            self::fail('The first run was expected to crash');
        } catch (SimulatedCrash) {
        }

        $result = $this->service->handle($this->november, $this->now);

        self::assertSame($this->ids($closedByRetry), $result->closed);
        self::assertSame($this->ids($skippedByRetry), $result->alreadyClosed);
        $this->assertBothCategoriesClosedExactlyOnce();
    }

    /**
     * @return iterable<string, array{int, list<string>, list<string>}>
     */
    public static function crashPoints(): iterable
    {
        yield 'first category, December not saved' => [1, ['groceries', 'transport'], []];
        yield 'first category, December saved, November not closed' => [2, ['groceries', 'transport'], []];
        yield 'second category, December not saved' => [3, ['transport'], ['groceries']];
        yield 'second category, December saved, November not closed' => [4, ['transport'], ['groceries']];
    }

    public function testSecondCloseAddsNoEvents(): void
    {
        $this->service->handle($this->november, $this->now);
        $this->assertBothCategoriesClosedExactlyOnce();
        $eventsAfterFirstClose = $this->store->count();

        $result = $this->service->handle($this->november, $this->now);

        self::assertSame($eventsAfterFirstClose, $this->store->count());
        self::assertSame([], $result->closed);
        self::assertSame([], $result->rolledOver);
        self::assertSame($this->ids(['groceries', 'transport']), $result->alreadyClosed);
    }

    private function assertBothCategoriesClosedExactlyOnce(): void
    {
        foreach ([[$this->groceries, '600.0000', '100.0000'], [$this->transport, '250.0000', '50.0000']] as [$categoryId, $decemberLimit, $carried]) {
            $november = $this->store->loadEvents($this->november, $categoryId);
            self::assertSame(
                [CategoryBudgetDefined::class, CategoryBudgetConsumptionRecorded::class, BudgetPeriodClosed::class, BudgetRolledOver::class],
                self::classesOf($november),
            );
            $december = $this->store->loadEvents($this->december, $categoryId);
            self::assertSame([CategoryBudgetDefined::class, CarryOverApplied::class], self::classesOf($december));

            // Conservation: what left November is exactly what December received
            self::assertSame($carried, $november[3]->event()->amount()->amount());
            self::assertSame($carried, $december[1]->event()->amount()->amount());
            self::assertSame(
                $decemberLimit,
                $this->store->findByPeriodAndCategory($this->december, $categoryId)?->effectiveLimit()->amount(),
            );
        }
    }

    private function givenNovemberBudget(CategoryId $categoryId, string $limit, string $spent): void
    {
        $budget = CategoryBudget::define($this->november, $categoryId, Money::fromString($limit));
        $budget->recordSpending(Money::fromString($spent), new \DateTimeImmutable('2026-11-15 12:00:00 UTC'));
        $this->store->saveEvents($this->november, $categoryId, $budget->getDomainEvents(), 0);
    }

    /**
     * @param list<string> $names data providers run before setUp(), so they name the categories instead of holding ids
     *
     * @return list<string>
     */
    private function ids(array $names): array
    {
        $ids = ['groceries' => $this->groceries->toString(), 'transport' => $this->transport->toString()];

        return array_map(static fn (string $name): string => $ids[$name], $names);
    }

    /**
     * @param list<StoredEvent> $events
     *
     * @return list<class-string>
     */
    private static function classesOf(array $events): array
    {
        return array_map(static fn (StoredEvent $e): string => $e->event()::class, $events);
    }
}

final class SimulatedCrash extends \RuntimeException
{
}

/**
 * Keeps the contract of the real event store: one stream per (period, category), optimistic version check,
 * a batch is saved entirely or not at all.
 */
final class InMemoryBudgetEventStore implements BudgetEventStoreRepositoryInterface
{
    /** @var array<string, array<string, list<StoredEvent>>> period => category id => events */
    private array $streams = [];
    private ?int $savesUntilCrash = null;

    // Fails once, on the n-th save from now
    public function failOnSave(int $n): void
    {
        $this->savesUntilCrash = $n;
    }

    public function count(): int
    {
        return \count(iterator_to_array($this->loadAll(), false));
    }

    public function saveEvents(Period $period, CategoryId $categoryId, array $newEvents, int $expectedVersion): array
    {
        if (null !== $this->savesUntilCrash && 0 === --$this->savesUntilCrash) {
            $this->savesUntilCrash = null;
            throw new SimulatedCrash('Event store is down');
        }

        $currentVersion = \count($this->loadEvents($period, $categoryId));
        if ($currentVersion !== $expectedVersion) {
            throw new ConcurrencyConflictException($period->toString().' '.$categoryId->toString(), $expectedVersion, $currentVersion);
        }

        $stored = array_map(
            static fn (DomainEvent $event, int $i): StoredEvent => new StoredEvent($event, $expectedVersion + $i + 1, $event->occurredAt()),
            $newEvents,
            array_keys($newEvents),
        );
        if ([] !== $stored) {
            $this->streams[$period->toString()][$categoryId->toString()] = [...$this->loadEvents($period, $categoryId), ...$stored];
        }

        return $stored;
    }

    public function loadEvents(Period $period, CategoryId $categoryId): array
    {
        return $this->streams[$period->toString()][$categoryId->toString()] ?? [];
    }

    public function loadAll(): iterable
    {
        foreach ($this->streams as $categories) {
            foreach ($categories as $events) {
                yield from $events;
            }
        }
    }

    public function findByPeriodAndCategory(Period $period, CategoryId $categoryId): ?CategoryBudget
    {
        $events = $this->loadEvents($period, $categoryId);

        return [] === $events ? null : CategoryBudget::rehydrate($events);
    }

    public function getCategoriesIdsFromPeriod(Period $period): array
    {
        return array_keys($this->streams[$period->toString()] ?? []);
    }
}
