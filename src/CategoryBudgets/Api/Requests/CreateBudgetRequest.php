<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Api\Requests;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateBudgetRequest
{
    public function __construct(
        // Year-month "YYYY-MM", month 01..12
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/^\d{4}-(0[1-9]|1[0-2])$/', message: 'Must be a year-month in the format YYYY-MM.')]
        public string $period,

        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $categoryId,

        // A JSON number (1000, 1000.5); a decimal string ("1000.50") is also accepted and keeps the exact value.
        // The regex also rejects negative amounts.
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/^\d+(\.\d{1,4})?$/', message: 'Must be a non-negative amount with at most 4 decimal places.')]
        public string|int|float $limit,
    ) {}
}
