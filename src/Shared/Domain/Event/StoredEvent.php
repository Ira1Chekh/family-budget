<?php

declare(strict_types=1);

namespace App\Shared\Domain\Event;

// A domain event as it was persisted in the event store, together with its position in the aggregate's stream
final readonly class StoredEvent
{
    public function __construct(
        private DomainEvent $event,
        private int $sequenceNumber,
        private \DateTimeImmutable $occurredAt,
    ) {
    }

    public function event(): DomainEvent
    {
        return $this->event;
    }

    public function sequenceNumber(): int
    {
        return $this->sequenceNumber;
    }

    public function occurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
