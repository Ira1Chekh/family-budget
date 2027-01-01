<?php

namespace App\Transactions\Application\Services;

use App\Accounts\Application\Exceptions\AccountAccessDeniedException;
use App\Accounts\Application\Handlers\AccountsProjectionHandler;
use App\Accounts\Domain\Entities\Account;
use App\Accounts\Domain\Exceptions\AccountNotFoundException;
use App\Accounts\Domain\Repository\AccountEventStoreRepositoryInterface;
use App\Categories\Domain\Exceptions\CategoryNotFoundException;
use App\Categories\Domain\Repository\CategoryEventStoreRepositoryInterface;
use App\CategoryBudgets\Application\Handlers\CategoryBudgetsProjectionHandler;
use App\CategoryBudgets\Domain\Entities\CategoryBudget;
use App\CategoryBudgets\Domain\Repository\BudgetEventStoreRepositoryInterface;
use App\CategoryBudgets\Domain\ValueObjects\Period;
use App\Shared\Domain\Exception\ConcurrencyConflictException;
use App\Shared\Domain\ValueObjects\AccountId;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\ValueObjects\TransactionId;
use App\Transactions\Application\Command\RecordTransactionCommand;
use App\Transactions\Application\Exceptions\TransactionCompensatedException;
use App\Transactions\Application\Handlers\TransactionProjectionHandler;
use App\Transactions\Domain\Events\TransactionRecorded;
use App\Transactions\Domain\Repository\TransactionEventStoreRepositoryInterface;
use DateTimeZone;

final class TransactionService
{
    public function __construct(
        private AccountEventStoreRepositoryInterface     $accountEventStoreRepository,
        private BudgetEventStoreRepositoryInterface      $budgetEventStoreRepository,
        private TransactionEventStoreRepositoryInterface $transactionEventStoreRepository,
        private CategoryEventStoreRepositoryInterface    $categoryEventStoreRepository,
        private TransactionProjectionHandler             $transactionProjectionHandler,
        private AccountsProjectionHandler                $accountsProjectionHandler,
        private CategoryBudgetsProjectionHandler         $budgetsProjectionHandler,
    )
    {
    }

    /**
     * No-budget policy: a (category, period) without a budget is unlimited. The transaction is accepted and the
     * account is debited, but nothing is written on the budget side: no event, no projection row.
     * Deliberate change from Labs 4-5, where a missing budget was an error: people spend in a category before they
     * set a limit for it. Consequence: a budget defined later in the month starts from 0 and does not include
     * the spending recorded before it.
     * Alternative: reject the transaction with 400. Rejected: the money has already been spent in the real world.
     *
     * @throws AccountNotFoundException
     * @throws CategoryNotFoundException
     */
    public function __invoke(RecordTransactionCommand $command): RecordTransactionResult
    {
        $now = $command->occurredAt()->setTimezone(new DateTimeZone('UTC'));

        $account = $this->getAccount($command->accountId());
        if (!$account->isOwnedBy($command->ownerId())) {
            throw new AccountAccessDeniedException();
        }
        if ([] === $this->categoryEventStoreRepository->loadEvents($command->categoryId())) {
            throw new CategoryNotFoundException();
        }
        $budget = $this->findCurrentBudget($now, $command->categoryId());

        $account->withdraw($command->ownerId(), $command->amount(), $now);
        $budget?->recordSpending($command->amount(), $now);

        $storedAccountEvents = $this->accountEventStoreRepository->saveEvents(
            accountId: $account->getAccountId(),
            newEvents: $account->getDomainEvents(),
            expectedVersion: $account->version()
        );
        $account->clearDomainEvents();
        foreach ($storedAccountEvents as $storedAccountEvent) {
            $this->accountsProjectionHandler->handle($storedAccountEvent);
        }

        if (null !== $budget) {
            $this->saveBudgetOrCompensate($budget, $command, $now);
        }

        $transactionId = TransactionId::generate();
        $event = new TransactionRecorded(
            transactionId: $transactionId,
            accountId: $command->accountId(),
            categoryId: $command->categoryId(),
            amount: $command->amount(),
            description: $command->description(),
            occurredAt: $now,
        );
        $storedEvents = $this->transactionEventStoreRepository->saveEvents($transactionId, [$event], 0);

        foreach ($storedEvents as $storedEvent) {
            $this->transactionProjectionHandler->handle($storedEvent);
        }

        return new RecordTransactionResult($transactionId, $account->balance(), $budget?->amountSpent());
    }

    private function saveBudgetOrCompensate(CategoryBudget $budget, RecordTransactionCommand $command, \DateTimeImmutable $now): void
    {
        /*
         * Cross-aggregate consistency.
         * Account and CategoryBudget live in separate event streams, so the two writes (withdrawal in __invoke, budget here) are NOT atomic.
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
                period: $budget->period(),
                categoryId: $budget->categoryId(),
                newEvents: $budget->getDomainEvents(),
                expectedVersion: $budget->version()
            );
            $budget->clearDomainEvents();
        } catch (\Throwable $exception) {
            $account = $this->getAccount($command->accountId());
            $account->compensateWithdrawal($command->ownerId(), $command->amount(), $now);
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
    }

    private function getAccount(AccountId $accountId): Account
    {
        $storedEvents = $this->accountEventStoreRepository->loadEvents($accountId);

        if ($storedEvents === []) {
            throw new AccountNotFoundException();
        }

        return Account::rehydrate($storedEvents);
    }

    private function findCurrentBudget(\DateTimeImmutable $now, CategoryId $categoryId): ?CategoryBudget
    {
        $period = new Period(
            (int) $now->format('Y'),
            (int) $now->format('n'),
        );
        $storedEvents = $this->budgetEventStoreRepository->loadEvents($period, $categoryId);

        return [] === $storedEvents ? null : CategoryBudget::rehydrate($storedEvents);
    }
}
