<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Application\Handlers;

use App\CategoryBudgets\Application\Port\Out\CategoryBudgetProjectionStore;
use App\CategoryBudgets\Domain\Events\BudgetPeriodClosed;
use App\CategoryBudgets\Domain\Events\BudgetRolledOver;
use App\CategoryBudgets\Domain\Events\CarryOverApplied;
use App\CategoryBudgets\Domain\Events\CategoryBudgetConsumptionRecorded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetDefined;
use App\CategoryBudgets\Domain\Events\CategoryBudgetExceeded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetNoLongerExceeded;
use App\CategoryBudgets\Domain\Events\CategoryBudgetRefunded;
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
            $event instanceof BudgetPeriodClosed => $this->projectionStore->closePeriod(
                period: $event->period(),
                categoryId: $event->categoryId(),
                sequenceNumber: $sequenceNumber,
            ),
            // The carried-over money is shown on the receiving budget (CarryOverApplied); here only the sequence moves on
            $event instanceof BudgetRolledOver => $this->projectionStore->advanceSequence(
                period: $event->period(),
                categoryId: $event->categoryId(),
                sequenceNumber: $sequenceNumber,
            ),
            $event instanceof CarryOverApplied => $this->projectionStore->applyCarryOver(
                period: $event->period(),
                categoryId: $event->categoryId(),
                amount: $event->amount(),
                sequenceNumber: $sequenceNumber,
            ),
            $event instanceof CategoryBudgetRefunded => $this->projectionStore->refund(
                period: $event->period(),
                categoryId: $event->categoryId(),
                amount: $event->amount(),
                sequenceNumber: $sequenceNumber,
            ),
            default => throw new \LogicException(sprintf('CategoryBudgets projection cannot apply unknown event %s', $event::class)),
        };
    }
}
