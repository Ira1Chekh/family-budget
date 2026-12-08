<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure\Persistence\Idempotency;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Schema-only mapping: describes idempotency_keys so doctrine:migrations:diff knows the table.
 * Never loaded or persisted through the EntityManager - all reads/writes go through DBAL
 * (see IdempotencyKeyAdapter), hence no constructor or accessors.
 */
#[ORM\Entity]
#[ORM\Table(name: 'idempotency_keys')]
class IdempotencyKeyRecord
{
    #[ORM\Id]
    #[ORM\Column(name: 'key', type: 'string', length: 255)]
    private string $key;

    // sha256 of the request payload: the same key with a different payload is rejected
    #[ORM\Column(name: 'request_hash', type: 'string', length: 64, options: ['fixed' => true])]
    private string $requestHash;

    // null while the first request with this key is still running
    #[ORM\Column(name: 'account_id', type: 'uuid', nullable: true)]
    private ?Uuid $accountId;

    #[ORM\Column(name: 'created_at', type: 'datetimetz_immutable', options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $createdAt;
}
