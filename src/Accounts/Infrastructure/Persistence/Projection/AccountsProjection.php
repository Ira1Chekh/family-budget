<?php

declare(strict_types=1);

namespace App\Accounts\Infrastructure\Persistence\Projection;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Schema-only mapping: describes accounts_projection so doctrine:migrations:diff knows the table.
 * Never loaded or persisted through the EntityManager - all reads/writes go through DBAL
 * (see AccountProjectionAdapter), hence no constructor or accessors.
 */
#[ORM\Entity]
#[ORM\Table(name: 'accounts_projection')]
#[ORM\Index(name: 'idx_accounts_projection_seq', columns: ['last_sequence_number'])]
#[ORM\Index(name: 'idx_accounts_projection_owners', columns: ['owners'])]
class AccountsProjection
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $accountId;

    /** @var list<string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true])]
    private array $owners;

    #[ORM\Column(type: 'decimal', precision: 20, scale: 4, options: ['default' => 0])]
    private string $balance;

    #[ORM\Column(name: 'created_date', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdDate;

    #[ORM\Column(name: 'last_sequence_number', type: 'bigint', options: ['default' => 0])]
    private int $lastSequenceNumber;

}
