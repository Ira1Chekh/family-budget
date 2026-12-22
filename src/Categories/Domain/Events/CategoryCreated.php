<?php

namespace App\Categories\Domain\Events;

use App\Shared\Domain\ValueObjects\CategoryId;
use App\Shared\Domain\Event\DomainEvent;
use DateTimeImmutable;

final readonly class CategoryCreated implements DomainEvent
{
    public function __construct(
        private CategoryId $categoryId,
        private string $name,
        private DateTimeImmutable $occurredAt,
    ) {
    }

    public function categoryId(): CategoryId
    {
        return $this->categoryId;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
