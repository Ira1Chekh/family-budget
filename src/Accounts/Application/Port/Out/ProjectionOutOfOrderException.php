<?php

declare(strict_types=1);

namespace App\Accounts\Application\Port\Out;

/**
 * The event arrived before an earlier event of the same stream was applied (or before the row exists).
 * With synchronous dispatch this means an event was skipped (a bug); with an async transport (Kafka) it is
 * retryable: redeliver the message once the missing event has been processed.
 */
final class ProjectionOutOfOrderException extends \RuntimeException
{
    public function __construct(string $accountId, int $sequenceNumber, ?int $lastAppliedSequenceNumber)
    {
        parent::__construct(sprintf(
            'Cannot apply event #%d to account projection "%s": last applied event is %s',
            $sequenceNumber,
            $accountId,
            null === $lastAppliedSequenceNumber ? 'none (row does not exist)' : '#'.$lastAppliedSequenceNumber,
        ));
    }
}
