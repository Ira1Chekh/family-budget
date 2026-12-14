<?php

declare(strict_types=1);

namespace App\Budgets\Application\Handlers;

use App\Budgets\Application\Port\Out\BudgetProjectionStore;
use App\Budgets\Domain\Events\BudgetConsumptionRecorded;
use App\Budgets\Domain\Events\BudgetDefined;
use App\Budgets\Domain\Events\BudgetExceeded;
use App\Budgets\Domain\Events\BudgetNoLongerExceeded;
use App\Budgets\Domain\Events\BudgetPeriodClosed;
use App\Shared\Domain\Event\StoredEvent;

final class BudgetsProjectionHandler
{
    public function __construct(
        private BudgetProjectionStore $projectionStore,
    )
    {}

    public function handle(StoredEvent $storedEvent): void
    {
        $event = $storedEvent->event();
        $sequenceNumber = $storedEvent->sequenceNumber();

        match (true) {
            $event instanceof BudgetDefined => $this->projectionStore->upsertDefinition(
                period: $event->period(),
                budgetId: $event->budgetId(),
                limitAmount: $event->limitAmount(),
                sequenceNumber: $sequenceNumber,
            ),
            $event instanceof BudgetConsumptionRecorded => $this->projectionStore->addSpending(
                period: $event->period(),
                amount: $event->amount(),
                sequenceNumber: $sequenceNumber,
            ),
            $event instanceof BudgetExceeded => $this->projectionStore->markExceededFlag(
                period: $event->period(),
                sequenceNumber: $sequenceNumber,
                isExceeded: true
            ),
            $event instanceof BudgetNoLongerExceeded => $this->projectionStore->markExceededFlag(
                period: $event->period(),
                sequenceNumber: $sequenceNumber,
                isExceeded: false
            ),
            $event instanceof BudgetPeriodClosed => null,
            default => throw new \LogicException(sprintf('Budgets projection cannot apply unknown event %s', $event::class)),
        };
    }
}
