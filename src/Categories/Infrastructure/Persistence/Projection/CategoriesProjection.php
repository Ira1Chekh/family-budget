<?php

declare(strict_types=1);

namespace App\Categories\Infrastructure\Persistence\Projection;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'categories_projection')]
class CategoriesProjection
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $categoryId;

    #[ORM\Column(type: 'string', length: 255, unique: true)]
    private string $name;

    #[ORM\Column(name: 'last_sequence_number', type: 'bigint')]
    private int $lastSequenceNumber;
}
