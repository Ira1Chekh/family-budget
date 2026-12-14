<?php

declare(strict_types=1);

namespace App\Budgets\Infrastructure\Persistence\Projection;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'budgets_projection')]
class BudgetsProjection
{
    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    private string $period;

    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $budgetId;

    #[ORM\Column(type: 'decimal', precision: 20, scale: 4)]
    private string $limitAmount;

    #[ORM\Column(type: 'decimal', precision: 20, scale: 4)]
    private string $spentAmount;

    #[ORM\Column(type: 'boolean')]
    private bool $isExceeded = false;

    #[ORM\Column(name: 'last_sequence_number', type: 'bigint')]
    private int $lastSequenceNumber;

}
