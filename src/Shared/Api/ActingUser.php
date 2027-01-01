<?php

namespace App\Shared\Api;

use Symfony\Component\HttpKernel\Attribute\ValueResolver;

#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class ActingUser extends ValueResolver
{
    public function __construct()
    {
        parent::__construct(ActingUserResolver::class);
    }
}
