<?php

declare(strict_types=1);

namespace App\CategoryBudgets\Api\Requests;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class ClosePeriodRequest
{
    public function __construct(
        // Year-month "YYYY-MM", month 01..12
        #[Assert\NotBlank]
        #[Assert\Regex(pattern: '/^\d{4}-(0[1-9]|1[0-2])$/', message: 'Must be a year-month in the format YYYY-MM.')]
        public string $period,
    ) {}

}
