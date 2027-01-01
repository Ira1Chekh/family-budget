<?php

namespace App\CategoryBudgets\Application\Services;

use App\Accounts\Application\Exceptions\AccountAccessDeniedException;
use App\Accounts\Application\Handlers\AccountsProjectionHandler;
use App\Accounts\Domain\Entities\Account;
use App\Accounts\Domain\Exceptions\AccountNotFoundException;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\CategoryBudgets\Application\Command\RecordRefundCommand;
use App\CategoryBudgets\Application\Handlers\CategoryBudgetsProjectionHandler;
use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Transactions\Application\Exceptions\TransactionNotFoundException;
use App\Transactions\Domain\Events\TransactionRecorded;
use App\Transactions\Domain\Repository\TransactionEventStoreRepositoryInterface;
use DateTimeZone;

final class RecordRefundService
{
    public function __construct(
        private BudgetEventStoreRepositoryInterface $budgetRepository,
        private CategoryBudgetsProjectionHandler $budgetsProjectionHandler,
        private TransactionEventStoreRepositoryInterface $transactionEventStoreRepository,
        private AccountEventStoreRepositoryInterface $accountEventStoreRepository,
        private AccountsProjectionHandler $accountsProjectionHandler,
    ) {
    }

    /**
     * Late-refund policy: a closed period is never changed. A refund that arrives after its period was closed is
     * checked against that period's net spending (rejected if larger), then recorded in the current open period,
     * whose net spending is reduced but never below zero. The account is always credited in full.
     * Without a budget only the account is credited.
     */
    public function handle(RecordRefundCommand $command): RecordRefundResult
    {
        $now = $command->occurredAt()->setTimezone(new DateTimeZone('UTC'));
        $amount = $command->amount();
        $events = $this->transactionEventStoreRepository->loadEvents($command->transactionId());

        if (empty($events)) {
            throw new TransactionNotFoundException();
        }

        /** @var TransactionRecorded $transactionRecorded */
        $transactionRecorded = $events[0]->event();

        $accountId = $transactionRecorded->accountId();
        $accountEvents = $this->accountEventStoreRepository->loadEvents($accountId);
        if (empty($accountEvents)) {
            throw new AccountNotFoundException();
        }
        $account = Account::rehydrate($accountEvents);
        if (!$account->isOwnedBy($command->ownerId())) {
            throw new AccountAccessDeniedException();
        }

        $categoryId = $transactionRecorded->categoryId();
        $transactionOccurredAt = $transactionRecorded->occurredAt();
        $transactionPeriod = new Period(
            (int) $transactionOccurredAt->format('Y'),
            (int) $transactionOccurredAt->format('n'),
        );

        $original = $this->budgetRepository->findByPeriodAndCategory($transactionPeriod, $categoryId);
        $target = $original;
        $changedBudget = null;

        if ($original?->isClosed()) {
            // Late refund: checked against the closed period, recorded in the current open one
            $original->assertCanRefund($amount);
            $target = $this->findOpenBudget($now, $categoryId);
            $target?->applyLateRefund($command->transactionId(), $amount, $now);
            if ($target !== null) {
                $changedBudget = $target;
            }
        } else {
            $original?->refund($command->transactionId(), $amount, $now);
            if ($original !== null) {
                $changedBudget = $original;
            }
        }


        $account->refund($command->ownerId(), $amount, $now);

        if ($changedBudget !== null) {
            $this->saveBudget($changedBudget);
        }
        $this->saveAccount($account);

        return new RecordRefundResult(
            transactionId: $command->transactionId(),
            accountId: $accountId,
            categoryId: $categoryId,
            period: $transactionPeriod
        );
    }

    private function findOpenBudget(\DateTimeImmutable $now, CategoryId $categoryId): ?CategoryBudget
    {
        $period = new Period((int) $now->format('Y'), (int) $now->format('n'));
        $budget = $this->budgetRepository->findByPeriodAndCategory($period, $categoryId);
        while ($budget?->isClosed()) {
            $period = $period->next();
            $budget = $this->budgetRepository->findByPeriodAndCategory($period, $categoryId);
        }

        return $budget;
    }

    private function saveBudget(CategoryBudget $budget): void
    {
        $storedEvents = $this->budgetRepository->saveEvents(
            period: $budget->period(),
            categoryId: $budget->categoryId(),
            newEvents: $budget->getDomainEvents(),
            expectedVersion: $budget->version()
        );
        $budget->clearDomainEvents();

        foreach ($storedEvents as $storedEvent) {
            $this->budgetsProjectionHandler->handle($storedEvent);
        }
    }

    private function saveAccount(Account $account): void
    {
        $storedEvents = $this->accountEventStoreRepository->saveEvents(
            accountId: $account->getAccountId(),
            newEvents: $account->getDomainEvents(),
            expectedVersion: $account->version()
        );
        $account->clearDomainEvents();

        foreach ($storedEvents as $storedEvent) {
            $this->accountsProjectionHandler->handle($storedEvent);
        }
    }
}
