<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence;

use App\Shared\Application\Port\Out\TransactionManager;
use Doctrine\ODM\MongoDB\DocumentManager;
use MongoDB\Client;
use MongoDB\Driver\Session;

use function MongoDB\with_transaction;

/**
 * Multi-document Mongo transaction. Adapters join it by passing sessionOptions() to every read/write.
 * Requires MongoDB to run as a replica set (standalone servers do not support transactions).
 */
final class MongoTransactionManager implements TransactionManager
{
    private readonly Client $client;
    private ?Session $session = null;

    public function __construct(DocumentManager $documentManager)
    {
        $this->client = $documentManager->getClient();
    }

    public function transactional(callable $operation): mixed
    {
        // Nested call joins the already running transaction
        if (null !== $this->session) {
            return $operation();
        }

        $session = $this->client->startSession();
        $this->session = $session;
        $result = null;

        try {
            // Commits on success, aborts and rethrows on exception, retries on transient errors (e.g. write conflict)
            with_transaction($session, static function () use ($operation, &$result): void {
                $result = $operation();
            });
        } finally {
            $this->session = null;
            $session->endSession();
        }

        return $result;
    }

    /** @return array{session?: Session} */
    public function sessionOptions(): array
    {
        return null === $this->session ? [] : ['session' => $this->session];
    }
}
