<?php

declare(strict_types=1);

namespace App\Tests\CategoryBudgets\Application;

use App\Categories\Domain\Events\CategoryCreated;
use App\Categories\Domain\Exceptions\CategoryNotFoundException;
use App\Categories\Domain\Repository\CategoryEventStoreRepositoryInterface;
use App\CategoryBudgets\Application\Handlers\CategoryBudgetsProjectionHandler;
use App\CategoryBudgets\Application\Port\Out\CategoryBudgetProjectionStore;
use App\CategoryBudgets\Application\Services\BudgetService;
use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Exceptions\BudgetAlreadyDefinedException;
use App\CategoryBudgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit test of the application service: check category -> check duplicate -> define -> save -> publish, no databases.
 * The repositories are mocks. CategoryBudgetsProjectionHandler is final, so instead of mocking it the real handler is
 * wired to a recording CategoryBudgetProjectionStore: the recorded calls show exactly what the service published.
 */
final class BudgetServiceTest extends TestCase
{
    private BudgetEventStoreRepositoryInterface&MockObject $repository;
    private CategoryEventStoreRepositoryInterface&MockObject $categoryRepository;
    private RecordingCategoryBudgetProjectionStore $projection;
    private BudgetService $service;
    private Period $period;
    private CategoryId $categoryId;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(BudgetEventStoreRepositoryInterface::class);
        $this->categoryRepository = $this->createMock(CategoryEventStoreRepositoryInterface::class);
        $this->projection = new RecordingCategoryBudgetProjectionStore();

        $this->service = new BudgetService(
            $this->repository,
            new CategoryBudgetsProjectionHandler($this->projection),
            $this->categoryRepository,
        );

        $this->period = new Period(2026, 5);
        $this->categoryId = CategoryId::generate();
    }

    public function testDefineBudgetForANewCategoryAndPeriodCreatesTheBudget(): void
    {
        $this->categoryExists();
        $this->repository->expects(self::once())
            ->method('findByPeriodAndCategory')
            ->with($this->period, $this->categoryId)
            ->willReturn(null);
        $saved = $this->expectSave();

        $this->service->defineBudget($this->period, $this->categoryId, Money::fromString('1000'));

        self::assertTrue($saved->period?->equals($this->period));
        self::assertTrue($saved->categoryId?->equals($this->categoryId));
        self::assertSame([CategoryBudgetDefined::class], array_map(static fn (DomainEvent $e): string => $e::class, $saved->events));
        self::assertSame(
            [['upsertDefinition', '2026-05', $this->categoryId->toString(), '1000.0000', 1]],
            $this->projection->calls,
        );
    }

    public function testUnknownCategoryIsRejectedAndNothingIsStored(): void
    {
        $this->categoryRepository->method('loadEvents')->with($this->categoryId)->willReturn([]);
        $this->repository->expects(self::never())->method('saveEvents');

        try {
            $this->service->defineBudget($this->period, $this->categoryId, Money::fromString('1000'));
            self::fail('Expected CategoryNotFoundException');
        } catch (CategoryNotFoundException) {
        }

        self::assertSame([], $this->projection->calls);
    }

    // Design choice (Task 6): a duplicate (categoryId, period) is 409, the stored limit is never overwritten
    public function testDuplicateBudgetIsRejectedAndTheLimitIsKept(): void
    {
        $this->categoryExists();
        $this->repository->method('findByPeriodAndCategory')->willReturn($this->loaded('1000'));
        $this->repository->expects(self::never())->method('saveEvents');

        try {
            $this->service->defineBudget($this->period, $this->categoryId, Money::fromString('500'));
            self::fail('Expected BudgetAlreadyDefinedException');
        } catch (BudgetAlreadyDefinedException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame('budget-already-defined', $e->errorCode());
        }

        self::assertSame([], $this->projection->calls);
    }

    // A concurrent request defined the same budget between the duplicate check and the append
    public function testConcurrentDefinitionIsReportedAsDuplicate(): void
    {
        $this->categoryExists();
        $this->repository->method('findByPeriodAndCategory')->willReturn(null);
        $this->repository->expects(self::once())->method('saveEvents')->willThrowException(
            new ConcurrencyConflictException('2026-05 '.$this->categoryId->toString(), 0, 1),
        );

        $this->expectException(BudgetAlreadyDefinedException::class);
        $this->service->defineBudget($this->period, $this->categoryId, Money::fromString('500'));
    }

    private function categoryExists(): void
    {
        $this->categoryRepository->method('loadEvents')->with($this->categoryId)->willReturn([
            new StoredEvent(new CategoryCreated($this->categoryId, 'Groceries', new \DateTimeImmutable()), 1, new \DateTimeImmutable()),
        ]);
    }

    /**
     * Expects exactly one saveEvents call for a new stream (version 0); it "stores" the events with the next
     * sequence numbers, like the real event store, and captures what was saved.
     */
    private function expectSave(): SavedEvents
    {
        $saved = new SavedEvents();
        $this->repository->expects(self::once())
            ->method('saveEvents')
            ->with(self::anything(), self::anything(), self::anything(), 0)
            ->willReturnCallback(static function (Period $period, CategoryId $categoryId, array $events, int $version) use ($saved): array {
                $saved->period = $period;
                $saved->categoryId = $categoryId;
                $saved->events = $events;

                return array_map(
                    static fn (DomainEvent $event, int $i): StoredEvent => new StoredEvent($event, $version + $i + 1, $event->occurredAt()),
                    $events,
                    array_keys($events),
                );
            });

        return $saved;
    }

    private function loaded(string $limit): CategoryBudget
    {
        $at = new \DateTimeImmutable();

        return CategoryBudget::rehydrate([
            new StoredEvent(new CategoryBudgetDefined($this->period, $this->categoryId, Money::fromString($limit), $at), 1, $at),
        ]);
    }
}

final class SavedEvents
{
    public ?Period $period = null;
    public ?CategoryId $categoryId = null;
    /** @var list<DomainEvent> */
    public array $events = [];
}

final class RecordingCategoryBudgetProjectionStore implements CategoryBudgetProjectionStore
{
    /** @var list<list<int|string>> */
    public array $calls = [];

    public function upsertDefinition(Period $period, CategoryId $categoryId, Money $limitAmount, int $sequenceNumber): void
    {
        $this->calls[] = ['upsertDefinition', $period->toString(), $categoryId->toString(), $limitAmount->amount(), $sequenceNumber];
    }

    public function addSpending(Period $period, CategoryId $categoryId, Money $amount, int $sequenceNumber): void
    {
        $this->calls[] = ['addSpending', $period->toString(), $categoryId->toString(), $amount->amount(), $sequenceNumber];
    }

    public function markExceededFlag(Period $period, CategoryId $categoryId, int $sequenceNumber, bool $isExceeded): void
    {
        $this->calls[] = [$isExceeded ? 'markExceeded' : 'markNoLongerExceeded', $period->toString(), $categoryId->toString(), $sequenceNumber];
    }

    public function clear(): void
    {
        $this->calls[] = ['clear'];
    }

    public function closePeriod(Period $period, CategoryId $categoryId, int $sequenceNumber): void
    {
        $this->calls[] = ['closePeriod', $period->toString(), $categoryId->toString(), $sequenceNumber];
    }

    public function applyCarryOver(Period $period, CategoryId $categoryId, Money $amount, int $sequenceNumber): void
    {
        $this->calls[] = ['applyCarryOver', $period->toString(), $categoryId->toString(), $amount->amount(), $sequenceNumber];
    }

    public function refund(Period $period, CategoryId $categoryId, Money $amount, int $sequenceNumber): void
    {
        $this->calls[] = ['refund', $period->toString(), $categoryId->toString(), $amount->amount(), $sequenceNumber];
    }

    public function advanceSequence(Period $period, CategoryId $categoryId, int $sequenceNumber): void
    {
        $this->calls[] = ['advanceSequence', $period->toString(), $categoryId->toString(), $sequenceNumber];
    }
}
