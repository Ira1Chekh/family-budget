<?php

declare(strict_types=1);

namespace App\Categories\Domain\Entities;

use App\Categories\Domain\Events\CategoryCreated;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\Aggregate\AggregateRoot;
use App\Shared\Domain\Event\DomainEvent;

final class Category extends AggregateRoot
{
    private CategoryId $categoryId;
    private string $name;
    private int $version = 0;

    private function __construct()
    {
    }

    public function categoryId(): CategoryId
    {
        return $this->categoryId;
    }

    public function name(): string
    {
        return $this->name;
    }

    public static function create(CategoryId $categoryId, string $name, \DateTimeImmutable $occurredAt): self
    {
        $category = new self();
        $event = new CategoryCreated(
            categoryId: $categoryId,
            name: $name,
            occurredAt: $occurredAt
        );
        $category->apply($event);
        $category->registerEvent($event);

        return $category;
    }

    private function apply(DomainEvent $event): void
    {
        match (true) {
            $event instanceof CategoryCreated => $this->applyCategoryCreated($event),
            default => throw new \LogicException(sprintf('Category cannot apply unknown event %s', $event::class)),
        };
    }

    private function applyCategoryCreated(CategoryCreated $event): void
    {
        $this->categoryId = $event->categoryId();
        $this->name = $event->name();
    }

    public static function rehydrate(array $storedEvents): self
    {
        if ([] === $storedEvents) {
            throw new \InvalidArgumentException('Cannot rehydrate a Category without events');
        }

        $category = new self();

        foreach ($storedEvents as $storedEvent) {
            $category->apply($storedEvent->event());
            $category->version = $storedEvent->sequenceNumber();
        }

        return $category;
    }

    public function version(): int
    {
        return $this->version;
    }
}
