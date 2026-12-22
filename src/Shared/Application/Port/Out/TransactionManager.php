<?php

declare(strict_types=1);

namespace App\Shared\Application\Port\Out;

// Runs an operation atomically: every write made through the participating adapters commits or rolls back together
interface TransactionManager
{
    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function transactional(callable $operation): mixed;
}
