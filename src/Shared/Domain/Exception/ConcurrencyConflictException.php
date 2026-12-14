<?php

declare(strict_types=1);

namespace App\Shared\Domain\Exception;

use App\Shared\Exception\DomainException;

// The stream was changed by someone else since the aggregate was loaded; reload and retry the command
final class ConcurrencyConflictException extends \DomainException implements DomainException
{
    public function __construct(string $aggregateId, int $expectedVersion, ?int $actualVersion = null)
    {
        parent::__construct(
            null === $actualVersion
                ? sprintf('Concurrency conflict on %s: expected version %d is no longer current', $aggregateId, $expectedVersion)
                : sprintf('Concurrency conflict on %s: expected version %d, actual %d', $aggregateId, $expectedVersion, $actualVersion),
            409,
        );
    }

    public function errorCode(): string
    {
        return 'concurrency-conflict';
    }
}
