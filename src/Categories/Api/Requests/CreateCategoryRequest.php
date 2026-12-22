<?php

namespace App\Categories\Api\Requests;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateCategoryRequest
{
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        // VARCHAR(255) in categories_projection: a longer name would be stored as an event but never listed
        #[Assert\Length(max: 255, normalizer: 'trim')]
        public string $name,
    ) {}

}
