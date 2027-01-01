<?php

namespace App\Shared\Api;

use App\Shared\Domain\ValueObjects\UserId;
use App\Shared\Exception\InvalidActingUserException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsTargetedValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

#[AsTargetedValueResolver]
final class ActingUserResolver implements ValueResolverInterface
{
    private const string HEADER = 'X-User-Id';

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $value = trim((string) $request->headers->get(self::HEADER));
        if ('' === $value) {
            throw new InvalidActingUserException(self::HEADER.' header is required');
        }

        try {
            return [UserId::fromString($value)];
        } catch (\InvalidArgumentException) {
            throw new InvalidActingUserException(self::HEADER.' header must be a valid UUID');
        }
    }
}
