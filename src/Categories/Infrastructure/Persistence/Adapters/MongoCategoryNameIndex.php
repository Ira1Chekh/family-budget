<?php

declare(strict_types=1);

namespace App\Categories\Infrastructure\Persistence\Adapters;

use App\Categories\Application\Exceptions\CategoryNameAlreadyExistsException;
use App\Categories\Application\Port\Out\CategoryNameIndex;
use App\Shared\Infrastructure\Persistence\MongoTransactionManager;
use Doctrine\ODM\MongoDB\DocumentManager;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;

// Lives in the same Mongo database as category_events so both are written in one transaction
final class MongoCategoryNameIndex implements CategoryNameIndex
{
    private const string COLLECTION = 'category_name_index';
    private const int DUPLICATE_KEY = 11000;

    private readonly Collection $collection;

    public function __construct(
        DocumentManager $documentManager,
        private readonly MongoTransactionManager $transactionManager,
    ) {
        $this->collection = $documentManager->getClient()->selectCollection(
            (string) $documentManager->getConfiguration()->getDefaultDB(),
            self::COLLECTION,
        );
    }

    public function insert(string $canonicalName): void
    {
        try {
            // _id is always unique, so no extra index is needed
            $this->collection->insertOne(['_id' => $canonicalName], $this->transactionManager->sessionOptions());
        } catch (BulkWriteException $e) {
            foreach ($e->getWriteResult()->getWriteErrors() as $writeError) {
                if (self::DUPLICATE_KEY === $writeError->getCode()) {
                    throw new CategoryNameAlreadyExistsException($canonicalName);
                }
            }

            throw $e;
        }
    }
}
