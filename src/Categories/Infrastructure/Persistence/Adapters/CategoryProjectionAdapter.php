<?php

namespace App\Categories\Infrastructure\Persistence\Adapters;

use App\Categories\Application\Port\Out\CategoryProjectionStore;
use App\Categories\Application\Port\Out\CategoryView;
use App\Categories\Application\Port\Out\CategoryViews;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Exception\ProjectionOutOfOrderException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final class CategoryProjectionAdapter implements CategoryProjectionStore, CategoryViews
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function insertNewRow(
        CategoryId $categoryId,
        string $name,
        int $sequenceNumber,
    ): void {
        $affected = $this->connection->executeStatement(
            'INSERT INTO categories_projection (category_id, name, last_sequence_number)
             VALUES (:categoryId, :name, :sequenceNumber)
             ON CONFLICT (category_id) DO NOTHING',
            [
                'categoryId' => $categoryId->toString(),
                'name' => $name,
                'sequenceNumber' => $sequenceNumber,
            ],
            [
                'sequenceNumber' => ParameterType::INTEGER,
            ],
        );

        $this->ensureApplied($affected, $categoryId, $sequenceNumber);
    }

    private function ensureApplied(int $affected, CategoryId $categoryId, int $sequenceNumber): void
    {
        if ($affected > 0) {
            return;
        }

        $lastApplied = $this->connection->fetchOne(
            'SELECT last_sequence_number FROM categories_projection WHERE category_id = :id',
            ['id' => $categoryId->toString()],
        );
        $lastApplied = false === $lastApplied ? null : (int) $lastApplied;

        if (null !== $lastApplied && $lastApplied >= $sequenceNumber) {
            return;
        }

        throw new ProjectionOutOfOrderException($categoryId->toString(), $sequenceNumber, $lastApplied);
    }

    public function all(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT category_id, name FROM categories_projection ORDER BY name'
        );

        $categories = [];
        if (!empty($rows)) {
            foreach ($rows as $row) {
                $categories[] = self::toView($row);
            }
        }

        return $categories;
    }

    private static function toView(array $row): CategoryView
    {
        return new CategoryView(
            categoryId: (string) $row['category_id'],
            name: (string) $row['name'],
        );
    }

}
