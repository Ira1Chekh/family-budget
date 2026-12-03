<?php

declare(strict_types=1);

namespace App\accounts\api\health;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Liveness signal: the process is up and HTTP routing works.
 * Deliberately does not check database or Kafka connectivity.
 */
final class HealthController
{
    #[Route('/health', name: 'health', methods: ['GET'])]
    public function __invoke(): JsonResponse
    {
        return new JsonResponse(HealthStatus::up());
    }
}
