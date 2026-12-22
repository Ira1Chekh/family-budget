<?php

declare(strict_types=1);

namespace App\Transactions\Infrastructure\Persistence\Projection;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'transactions_projection')]
#[ORM\Index(name: 'idx_transactions_projection_account_category', columns: ['account_id', 'category_id', 'occurred_at'])]
class TransactionsProjection
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $transactionId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $accountId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $categoryId;

    #[ORM\Column(type: 'decimal', precision: 20, scale: 4)]
    private string $amount;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $description;

    #[ORM\Column(name: 'last_sequence_number', type: 'bigint')]
    private int $lastSequenceNumber;

    #[ORM\Column(name: 'occurred_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $occurredAt;
}
