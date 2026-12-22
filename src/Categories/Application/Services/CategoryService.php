<?php

declare(strict_types=1);

namespace App\Categories\Application\Services;

use App\Categories\Application\Command\CreateCategoryCommand;
use App\Categories\Application\Exceptions\CategoryNameAlreadyExistsException;
use App\Categories\Application\Handlers\CategoriesProjectionHandler;
use App\Categories\Application\Port\Out\CategoryNameIndex;
use App\Categories\Domain\Entities\Category;
use App\Categories\Domain\Repository\CategoryEventStoreRepositoryInterface;
use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Application\Port\Out\TransactionManager;
use App\Shared\Domain\Event\StoredEvent;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;

final class CategoryService
{
    public function __construct(
        private CategoryEventStoreRepositoryInterface $categoryEventStoreRepository,
        private CategoryNameIndex $categoryNameIndex,
        private TransactionManager $transactionManager,
        private CategoriesProjectionHandler $categoriesProjectionHandler,
        private ClockInterface $clock,
    ) {
    }

    private const string UNCATEGORIZED_NAME = 'Uncategorized';

    /** @throws CategoryNameAlreadyExistsException */
    public function create(CreateCategoryCommand $command): CategoryId
    {
        return $this->createCategory(CategoryId::generate(), $command->name());
    }

    /**
     * Creates the system "Uncategorized" category under its well-known id, if it does not exist yet.
     * Idempotent: safe to run on every deploy. Returns false when the category already existed.
     *
     * @throws CategoryNameAlreadyExistsException when a user category already took the name
     */
    public function ensureUncategorized(): bool
    {
        if ([] !== $this->categoryEventStoreRepository->loadEvents(CategoryId::uncategorized())) {
            return false;
        }

        $this->createCategory(CategoryId::uncategorized(), self::UNCATEGORIZED_NAME);

        return true;
    }

    /** @throws CategoryNameAlreadyExistsException */
    private function createCategory(CategoryId $categoryId, string $name): CategoryId
    {
        $displayName = self::normalize($name);
        // Only the reservation is case-insensitive; the event and the read model keep the name as it was typed
        $canonicalName = mb_strtolower($displayName, 'UTF-8');
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

        // The name reservation and the event append commit or roll back together:
        // if two requests race with the same name, the second one fails on the unique key and nothing is stored
        /** @var array{Category, list<StoredEvent>} $result */
        $result = $this->transactionManager->transactional(function () use ($categoryId, $displayName, $canonicalName, $now): array {
            $this->categoryNameIndex->insert($canonicalName);

            $category = Category::create(categoryId: $categoryId, name: $displayName, occurredAt: $now);
            $storedEvents = $this->categoryEventStoreRepository->saveEvents(
                categoryId: $category->categoryId(),
                newEvents: $category->getDomainEvents(),
                expectedVersion: $category->version(),
            );

            return [$category, $storedEvents];
        });

        [$category, $storedEvents] = $result;
        $category->clearDomainEvents();

        // Projection is updated only after the commit, so it never shows a category that was rolled back
        foreach ($storedEvents as $storedEvent) {
            $this->categoriesProjectionHandler->handle($storedEvent);
        }

        return $category->categoryId();
    }

    private static function normalize(string $name): string
    {
        $normalized = \Normalizer::normalize(trim($name), \Normalizer::FORM_C);
        if (false === $normalized) {
            throw new \DomainException('Category name is not a valid UTF-8 string');
        }

        if ('' === $normalized) {
            throw new \DomainException("Category name can't be empty");
        }

        return $normalized;
    }
}
