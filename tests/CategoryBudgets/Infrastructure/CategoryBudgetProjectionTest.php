<?php

declare(strict_types=1);

namespace App\Tests\CategoryBudgets\Infrastructure;

use App\CategoryBudgets\Application\Handlers\CategoryBudgetsProjectionHandler;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Events\CategoryBudgetExceeded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetNoLongerExceeded;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\CategoryBudgets\Infrastructure\Persistence\Adapters\CategoryBudgetProjectionAdapter;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\Event\StoredEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use App\Shared\Exception\ProjectionOutOfOrderException;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * T06: each CategoryBudget event, fed through CategoryBudgetsProjectionHandler into the real PostgreSQL
 * category_budgets_projection, produces the right row, keyed by (category_id, period).
 * The raw row is read with SQL, so the test does not depend on the read port.
 */
#[Group('integration')]
final class CategoryBudgetProjectionTest extends KernelTestCase
{
    private Connection $connection;
    private CategoryBudgetsProjectionHandler $handler;
    private CategoryId $categoryId;
    private Period $period;
    private int $sequenceNumber = 0;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->handler = new CategoryBudgetsProjectionHandler(new CategoryBudgetProjectionAdapter($this->connection));
        $this->categoryId = CategoryId::generate();
        // Far-future random period: never collides with other tests or earlier runs
        $this->period = new Period(random_int(3000, 9999), random_int(1, 12));
    }

    public function testBudgetDefinedInsertsTheRow(): void
    {
        $this->emit($this->defined('1000'));

        self::assertSame([
            'period' => $this->period->toString(),
            'category_id' => $this->categoryId->toString(),
            'limit_amount' => '1000.0000',
            'spent_amount' => '0.0000',
            'is_exceeded' => false,
            'last_sequence_number' => 1,
        ], $this->row());
    }

    public function testBudgetConsumptionRecordedAddsToSpent(): void
    {
        $this->emit($this->defined('1000'));
        $this->emit($this->consumed('150'));
        $this->emit($this->consumed('49.99'));

        $row = $this->row();
        self::assertSame('199.9900', $row['spent_amount']);
        self::assertFalse($row['is_exceeded']);
        self::assertSame(3, $row['last_sequence_number']);
    }

    public function testBudgetExceededSetsTheFlagAndKeepsSpent(): void
    {
        $this->emit($this->defined('100'));
        $this->emit($this->consumed('120'));
        $this->emit($this->exceeded('20'));

        $row = $this->row();
        self::assertSame('120.0000', $row['spent_amount']);
        self::assertTrue($row['is_exceeded']);
        self::assertSame(3, $row['last_sequence_number']);
    }

    // T09: the projection is a dumb translator, CategoryBudgetDefined never touches is_exceeded
    public function testRedefinitionKeepsSpentAndDoesNotTouchTheFlag(): void
    {
        $this->emit($this->defined('100'));
        $this->emit($this->consumed('120'));
        $this->emit($this->exceeded('20'));

        $this->emit($this->defined('200'));

        $row = $this->row();
        self::assertSame('200.0000', $row['limit_amount']);
        self::assertSame('120.0000', $row['spent_amount']);
        self::assertTrue($row['is_exceeded'], 'Only CategoryBudgetNoLongerExceeded may clear the flag');
        self::assertSame(4, $row['last_sequence_number']);
        self::assertSame(1, $this->rowCount(), 'Upsert by (category, period): still one row');
    }

    public function testBudgetNoLongerExceededClearsTheFlag(): void
    {
        $this->emit($this->defined('100'));
        $this->emit($this->consumed('120'));
        $this->emit($this->exceeded('20'));
        $this->emit($this->defined('200'));

        $this->emit($this->noLongerExceeded());

        $row = $this->row();
        self::assertFalse($row['is_exceeded']);
        self::assertSame('200.0000', $row['limit_amount']);
        self::assertSame('120.0000', $row['spent_amount']);
        self::assertSame(5, $row['last_sequence_number']);
    }

    // Lowering the limit below spent: the aggregate raises CategoryBudgetExceeded right after CategoryBudgetDefined
    public function testLoweringTheLimitSetsTheFlagOnlyThroughExceeded(): void
    {
        $this->emit($this->defined('100'));
        $this->emit($this->consumed('80'));

        $this->emit($this->defined('50'));
        self::assertFalse($this->row()['is_exceeded']);

        $this->emit($this->exceeded('30'));
        self::assertTrue($this->row()['is_exceeded']);
    }

    // Only the row of the event's (category, period) changes: another category in the same period is untouched
    public function testEventsUpdateOnlyTheirOwnCategoryRow(): void
    {
        $other = CategoryId::generate();
        $this->handler->handle(new StoredEvent(
            new CategoryBudgetDefined($this->period, $other, Money::fromString('300'), new \DateTimeImmutable()),
            1,
            new \DateTimeImmutable(),
        ));

        $this->emit($this->defined('100'));
        $this->emit($this->consumed('120'));
        $this->emit($this->exceeded('20'));

        $otherRow = $this->connection->fetchAssociative(
            'SELECT limit_amount, spent_amount, is_exceeded, last_sequence_number
               FROM category_budgets_projection WHERE period = :period AND category_id = :categoryId',
            ['period' => $this->period->toString(), 'categoryId' => $other->toString()],
        );
        self::assertSame(
            ['limit_amount' => '300.0000', 'spent_amount' => '0.0000', 'is_exceeded' => false, 'last_sequence_number' => 1],
            $otherRow,
        );
        self::assertSame('120.0000', $this->row()['spent_amount']);
    }

    public function testRedeliveredEventsAreNoOps(): void
    {
        $stream = [
            $this->stored($this->defined('100')),
            $this->stored($this->consumed('120')),
            $this->stored($this->exceeded('20')),
            $this->stored($this->defined('500')),
            $this->stored($this->noLongerExceeded()),
        ];
        foreach ($stream as $storedEvent) {
            $this->handler->handle($storedEvent);
        }
        $before = $this->row();

        // Redeliver everything, including the first CategoryBudgetDefined
        foreach ($stream as $storedEvent) {
            $this->handler->handle($storedEvent);
        }

        self::assertSame($before, $this->row());
        self::assertSame('120.0000', $before['spent_amount']);
        self::assertFalse($before['is_exceeded']);
    }

    public function testEventAfterAGapIsReported(): void
    {
        $this->emit($this->defined('100'));
        $this->sequenceNumber++; // event #2 never delivered

        $this->expectException(ProjectionOutOfOrderException::class);
        $this->emit($this->consumed('10'));
    }

    public function testConsumptionWithoutARowIsReported(): void
    {
        $this->sequenceNumber = 1;

        $this->expectException(ProjectionOutOfOrderException::class);
        $this->emit($this->consumed('10'));
    }

    private function defined(string $limit): CategoryBudgetDefined
    {
        return new CategoryBudgetDefined($this->period, $this->categoryId, Money::fromString($limit), new \DateTimeImmutable());
    }

    private function consumed(string $amount): CategoryBudgetConsumptionRecorded
    {
        return new CategoryBudgetConsumptionRecorded($this->period, $this->categoryId, Money::fromString($amount), Money::fromString($amount), new \DateTimeImmutable());
    }

    private function exceeded(string $amountOver): CategoryBudgetExceeded
    {
        return new CategoryBudgetExceeded($this->period, $this->categoryId, Money::fromString($amountOver), new \DateTimeImmutable());
    }

    private function noLongerExceeded(): CategoryBudgetNoLongerExceeded
    {
        return new CategoryBudgetNoLongerExceeded($this->period, $this->categoryId, new \DateTimeImmutable());
    }

    // Wraps the event with the next sequence number of the stream, as the event store would
    private function stored(DomainEvent $event): StoredEvent
    {
        return new StoredEvent($event, ++$this->sequenceNumber, $event->occurredAt());
    }

    private function emit(DomainEvent $event): void
    {
        $this->handler->handle($this->stored($event));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT period, category_id, limit_amount, spent_amount, is_exceeded, last_sequence_number
               FROM category_budgets_projection WHERE period = :period AND category_id = :categoryId',
            ['period' => $this->period->toString(), 'categoryId' => $this->categoryId->toString()],
        );
        self::assertIsArray($row, 'category_budgets_projection row expected');
        $row['last_sequence_number'] = (int) $row['last_sequence_number'];

        return $row;
    }

    private function rowCount(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM category_budgets_projection WHERE period = :period AND category_id = :categoryId',
            ['period' => $this->period->toString(), 'categoryId' => $this->categoryId->toString()],
        );
    }
}
