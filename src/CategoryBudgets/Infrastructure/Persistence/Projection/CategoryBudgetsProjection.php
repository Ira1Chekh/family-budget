<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Infrastructure\Persistence\Projection;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'category_budgets_projection')]
class CategoryBudgetsProjection
{
    // Field order defines the primary key order: (category_id, period)
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $categoryId;

    #[ORM\Id]
    #[ORM\Column(type: 'text')]
    private string $period;

    #[ORM\Column(type: 'decimal', precision: 20, scale: 4)]
    private string $limitAmount;

    #[ORM\Column(type: 'decimal', precision: 20, scale: 4, options: ['default' => 0])]
    private string $spentAmount;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $isExceeded = false;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $isClosed = false;

    #[ORM\Column(name: 'last_sequence_number', type: 'bigint')]
    private int $lastSequenceNumber;

}
