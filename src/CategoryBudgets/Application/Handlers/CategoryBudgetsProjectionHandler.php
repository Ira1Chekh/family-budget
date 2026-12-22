<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Application\Handlers;

use App\CategoryBudgets\Application\Port\Out\CategoryBudgetProjectionStore;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Events\CategoryBudgetExceeded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetNoLongerExceeded;
use App\Shared\Domain\Event\StoredEvent;

final class CategoryBudgetsProjectionHandler
{
    public function __construct(
        private CategoryBudgetProjectionStore $projectionStore,
    )
    {}

    public function handle(StoredEvent $storedEvent): void
    {
        $event = $storedEvent->event();
        $sequenceNumber = $storedEvent->sequenceNumber();

        match (true) {
            $event instanceof CategoryBudgetDefined => $this->projectionStore->upsertDefinition(
                period: $event->period(),
                categoryId: $event->categoryId(),
                limitAmount: $event->limitAmount(),
                sequenceNumber: $sequenceNumber,
            ),
            $event instanceof CategoryBudgetConsumptionRecorded => $this->projectionStore->addSpending(
                period: $event->period(),
                categoryId: $event->categoryId(),
                amount: $event->amount(),
                sequenceNumber: $sequenceNumber,
            ),
            $event instanceof CategoryBudgetExceeded => $this->projectionStore->markExceededFlag(
                period: $event->period(),
                categoryId: $event->categoryId(),
                sequenceNumber: $sequenceNumber,
                isExceeded: true
            ),
            $event instanceof CategoryBudgetNoLongerExceeded => $this->projectionStore->markExceededFlag(
                period: $event->period(),
                categoryId: $event->categoryId(),
                sequenceNumber: $sequenceNumber,
                isExceeded: false
            ),
            default => throw new \LogicException(sprintf('CategoryBudgets projection cannot apply unknown event %s', $event::class)),
        };
    }
}
