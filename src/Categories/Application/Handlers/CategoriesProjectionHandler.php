<?php

namespace App\Categories\Application\Handlers;

use App\Categories\Application\Port\Out\CategoryProjectionStore;
use App\Categories\Domain\Events\CategoryCreated;
use App\Shared\Domain\Event\StoredEvent;

final class CategoriesProjectionHandler
{
    public function __construct(
        private CategoryProjectionStore $categoryProjectionStore,
    ) {}

    public function handle(StoredEvent $storedEvent): void
    {
        $event = $storedEvent->event();
        $sequenceNumber = $storedEvent->sequenceNumber();

        match (true) {
            $event instanceof CategoryCreated => $this->categoryProjectionStore->insertNewRow(
                categoryId: $event->categoryId(),
                name: $event->name(),
                sequenceNumber: $sequenceNumber,
            ),

            default => throw new \LogicException(sprintf('Categories projection cannot apply unknown event %s', $event::class)),
        };
    }
}
