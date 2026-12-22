<?php

declare(strict_types=1);

namespace App\Tests\CategoryBudgets\Domain;

use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Events\CategoryBudgetExceeded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetNoLongerExceeded;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Event\DomainEvent;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The four CategoryBudget events: documented fields, immutable plain data carriers, and the audit order
 * CategoryBudgetConsumptionRecorded -> CategoryBudgetExceeded when spending crosses the limit.
 */
final class CategoryBudgetEventsTest extends TestCase
{
    public function testBudgetDefinedCarriesItsFields(): void
    {
        $categoryId = CategoryId::generate();
        $at = new \DateTimeImmutable('2026-05-10 12:00:00');

        $event = new CategoryBudgetDefined(new Period(2026, 5), $categoryId, Money::fromString('1000'), $at);

        self::assertSame($categoryId, $event->categoryId());
        self::assertSame('2026-05', $event->period()->toString());
        self::assertSame('1000.0000', $event->limitAmount()->amount());
        self::assertSame($at, $event->occurredAt());
    }

    public function testBudgetConsumptionRecordedCarriesItsFields(): void
    {
        $categoryId = CategoryId::generate();
        $at = new \DateTimeImmutable('2026-05-10 12:00:00');

        $event = new CategoryBudgetConsumptionRecorded(new Period(2026, 5), $categoryId, Money::fromString('150'), Money::fromString('400'), $at);

        self::assertSame($categoryId, $event->categoryId());
        self::assertSame('2026-05', $event->period()->toString());
        self::assertSame('150.0000', $event->amount()->amount());
        self::assertSame('400.0000', $event->newSpent()->amount());
        self::assertSame($at, $event->occurredAt());
    }

    public function testBudgetExceededCarriesItsFields(): void
    {
        $categoryId = CategoryId::generate();
        $at = new \DateTimeImmutable('2026-05-10 12:00:00');

        $event = new CategoryBudgetExceeded(new Period(2026, 5), $categoryId, Money::fromString('20'), $at);

        self::assertSame($categoryId, $event->categoryId());
        self::assertSame('2026-05', $event->period()->toString());
        self::assertSame('20.0000', $event->amountOver()->amount());
        self::assertSame($at, $event->occurredAt());
    }

    public function testBudgetNoLongerExceededCarriesItsFields(): void
    {
        $categoryId = CategoryId::generate();
        $at = new \DateTimeImmutable('2026-05-10 12:00:00');

        $event = new CategoryBudgetNoLongerExceeded(new Period(2026, 5), $categoryId, $at);

        self::assertSame($categoryId, $event->categoryId());
        self::assertSame('2026-05', $event->period()->toString());
        self::assertSame($at, $event->occurredAt());
    }

    /**
     * @return iterable<string, array{class-string, list<string>}>
     */
    public static function events(): iterable
    {
        yield 'CategoryBudgetDefined' => [CategoryBudgetDefined::class, ['period', 'categoryId', 'limitAmount', 'occurredAt']];
        yield 'CategoryBudgetConsumptionRecorded' => [CategoryBudgetConsumptionRecorded::class, ['period', 'categoryId', 'amount', 'newSpent', 'occurredAt']];
        yield 'CategoryBudgetExceeded' => [CategoryBudgetExceeded::class, ['period', 'categoryId', 'amountOver', 'occurredAt']];
        yield 'CategoryBudgetNoLongerExceeded' => [CategoryBudgetNoLongerExceeded::class, ['period', 'categoryId', 'occurredAt']];
    }

    /**
     * Stable shape: exactly the documented fields, in this order. Immutable: a final readonly class.
     * Plain data: only value objects and a date, no aggregates, repositories or framework types.
     *
     * @param class-string $class
     * @param list<string> $fields
     */
    #[DataProvider('events')]
    public function testEventIsAnImmutablePlainRecordWithTheDocumentedShape(string $class, array $fields): void
    {
        $reflection = new \ReflectionClass($class);

        self::assertTrue($reflection->implementsInterface(DomainEvent::class));
        self::assertTrue($reflection->isFinal());
        self::assertTrue($reflection->isReadOnly());
        self::assertSame('App\CategoryBudgets\Domain\Events', $reflection->getNamespaceName());

        $parameters = $reflection->getConstructor()?->getParameters() ?? [];
        self::assertSame($fields, array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $parameters));

        $allowedTypes = [CategoryId::class, Period::class, Money::class, \DateTimeImmutable::class];
        foreach ($parameters as $parameter) {
            $type = $parameter->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $type);
            self::assertContains($type->getName(), $allowedTypes, sprintf('%s::$%s', $class, $parameter->getName()));
        }
    }

    public function testCrossingTheLimitRecordsConsumptionThenExceeded(): void
    {
        $period = new Period(2026, 5);
        $categoryId = CategoryId::generate();
        $budget = CategoryBudget::define($period, $categoryId, Money::fromString('100'));
        $budget->recordSpending(Money::fromString('60'));
        $budget->recordSpending(Money::fromString('60'));

        $events = $budget->getDomainEvents();

        self::assertSame(
            [CategoryBudgetDefined::class, CategoryBudgetConsumptionRecorded::class, CategoryBudgetConsumptionRecorded::class, CategoryBudgetExceeded::class],
            array_map(static fn (DomainEvent $e): string => $e::class, $events),
        );

        $exceeded = $events[3];
        self::assertInstanceOf(CategoryBudgetExceeded::class, $exceeded);
        self::assertSame('20.0000', $exceeded->amountOver()->amount());
        // Every event carries the composite key (categoryId, period): the stream and projection key
        foreach ($events as $event) {
            self::assertTrue($event->categoryId()->equals($categoryId));
            self::assertTrue($event->period()->equals($period));
        }
    }
}
