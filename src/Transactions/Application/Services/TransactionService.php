<?php

namespace App\Transactions\Application\Services;

use App\Accounts\Application\Handlers\AccountsProjectionHandler;
use App\Accounts\Domain\Entities\Account;
use App\Accounts\Domain\Exceptions\AccountNotFoundException;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\Accounts\Domain\ValueObjects\AccountId;
use App\Budgets\Application\Handlers\BudgetsProjectionHandler;
use App\Budgets\Domain\Entities\Budget;
use App\Budgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\Budgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Transactions\Application\Command\RecordTransactionCommand;
use App\Transactions\Application\Exceptions\TransactionCompensatedException;
use App\Transactions\Application\Handlers\TransactionProjectionHandler;
use App\Transactions\Domain\Events\TransactionRecorded;
use App\Transactions\Domain\Exceptions\NoBudgetForCurrentPeriodException;
use App\Transactions\Domain\Repository\TransactionEventStoreRepositoryInterface;
use App\Transactions\Domain\ValueObjects\TransactionId;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;

final class TransactionService
{
    public function __construct(
        private AccountEventStoreRepositoryInterface $accountEventStoreRepository,
        private BudgetEventStoreRepositoryInterface $budgetEventStoreRepository,
        private TransactionEventStoreRepositoryInterface $transactionEventStoreRepository,
        private TransactionProjectionHandler $transactionProjectionHandler,
        private AccountsProjectionHandler $accountsProjectionHandler,
        private BudgetsProjectionHandler $budgetsProjectionHandler,
        private ClockInterface $clock,
    )
    {
    }

    public function __invoke(RecordTransactionCommand $command): RecordTransactionResult
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

        $account = $this->getAccount($command->accountId());
        $budget = $this->getCurrentBudget($now);

        $account->withdraw($command->amount());
        $budget->recordSpending($command->amount());

        $storedAccountEvents = $this->accountEventStoreRepository->saveEvents(
            accountId: $account->getAccountId(),
            newEvents: $account->getDomainEvents(),
            expectedVersion: $account->version()
        );
        $account->clearDomainEvents();
        foreach ($storedAccountEvents as $storedAccountEvent) {
            $this->accountsProjectionHandler->handle($storedAccountEvent);
        }

        /*
         * Cross-aggregate consistency.
         * Account and Budget live in separate event streams, so the two writes below are NOT atomic.
         * Order is fixed: account first, then budget.
         *
         * Failure window: if the budget write fails (concurrency conflict, Mongo down, process crash)
         * after MoneyWithdrawn is already stored, the money is gone from the account but not counted in
         * the budget. Mitigation: we append WithdrawalCompensated to the account stream, restoring the
         * balance, and fail the request — no TransactionRecorded is written on this path.
         * A concurrency conflict on the budget stream is rethrown as is (409), any other failure becomes
         * TransactionCompensatedException (503).
         *
         * NOT protected (residual window):
         *  - the process crashes between the two writes (no compensation runs at all);
         *  - the compensation write itself fails;
         *  - appending TransactionRecorded fails after both aggregate writes succeeded.
         * In these cases the error propagates and the streams stay inconsistent. A saga/outbox would close this gap.
         */
        try {
            $storedBudgetEvents = $this->budgetEventStoreRepository->saveEvents(
                budgetId: $budget->budgetId(),
                newEvents: $budget->getDomainEvents(),
                expectedVersion: $budget->version()
            );
            $budget->clearDomainEvents();
        } catch (\Throwable $exception) {
            $account = $this->getAccount($command->accountId());
            $account->compensateWithdrawal($command->amount());
            $storedEvents = $this->accountEventStoreRepository->saveEvents(
                accountId: $account->getAccountId(),
                newEvents: $account->getDomainEvents(),
                expectedVersion: $account->version()
            );
            $account->clearDomainEvents();

            foreach ($storedEvents as $storedEvent) {
                $this->accountsProjectionHandler->handle($storedEvent);
            }

            if ($exception instanceof ConcurrencyConflictException) {
                throw $exception;
            }

            throw new TransactionCompensatedException($exception);
        }

        foreach ($storedBudgetEvents as $storedBudgetEvent) {
            $this->budgetsProjectionHandler->handle($storedBudgetEvent);
        }

        $transactionId = TransactionId::generate();
        $event = new TransactionRecorded(
            transactionId: $transactionId,
            accountId: $command->accountId(),
            amount: $command->amount(),
            reference: $command->reference(),
            occurredAt: $now,
        );
        $storedEvents = $this->transactionEventStoreRepository->saveEvents($transactionId, [$event], 0);

        foreach ($storedEvents as $storedEvent) {
            $this->transactionProjectionHandler->handle($storedEvent);
        }

        return new RecordTransactionResult($transactionId, $account->balance(), $budget->amountSpent());
    }

    private function getAccount(AccountId $accountId): Account
    {
        $storedEvents = $this->accountEventStoreRepository->loadEvents($accountId);

        if ($storedEvents === []) {
            throw new AccountNotFoundException();
        }

        return Account::rehydrate($storedEvents);
    }

    private function getCurrentBudget(\DateTimeImmutable $now): Budget
    {
        $period = new Period(
            (int) $now->format('Y'),
            (int) $now->format('n'),
        );
        $storedEvents = $this->budgetEventStoreRepository->loadEvents($period);

        if ($storedEvents === []) {
            throw new NoBudgetForCurrentPeriodException($period);
        }

        return Budget::rehydrate($storedEvents);
    }
}
