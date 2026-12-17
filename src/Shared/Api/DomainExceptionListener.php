<?php

declare(strict_types=1);

namespace App\Shared\Api;

use App\Shared\Exception\DomainException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The single error mapping for all bounded contexts: turns business-rule failures (exceptions marked with
 * App\Shared\Exception\DomainException) into a JSON error response { "error": "<code>", "message": "<text>" }.
 * The status comes from the exception code (e.g. 400 invalid input, 404 not found, 409 concurrency conflict,
 * 422 business rule, 503 operation reversed by compensation - retry later).
 * A 400 raised by the request mapping (#[MapRequestPayload]: malformed JSON, or validation on an endpoint
 * configured with validationFailedStatusCode: 400) gets the same shape with the "invalid-input" code.
 * Any other exception is left to Symfony and stays a 500.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION)]
final class DomainExceptionListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();

        if ($exception instanceof HttpExceptionInterface && Response::HTTP_BAD_REQUEST === $exception->getStatusCode()) {
            $event->setResponse(new JsonResponse(
                ['error' => 'invalid-input', 'message' => self::invalidInputMessage($exception)],
                Response::HTTP_BAD_REQUEST,
            ));

            return;
        }

        if (!$exception instanceof DomainException) {
            return;
        }

        $code = $exception->getCode();
        // A domain exception is the client's problem (4xx); the only server-side status allowed is 503 -
        // the request was rolled back by compensation and can be retried. Anything else falls back to 422
        $isClientError = is_int($code) && $code >= 400 && $code < 500;
        $status = $isClientError || Response::HTTP_SERVICE_UNAVAILABLE === $code ? $code : Response::HTTP_UNPROCESSABLE_ENTITY;

        $event->setResponse(new JsonResponse(
            ['error' => $exception->errorCode(), 'message' => $exception->getMessage()],
            $status,
        ));
    }

    private static function invalidInputMessage(\Throwable $exception): string
    {
        $previous = $exception->getPrevious();
        if (!$previous instanceof ValidationFailedException) {
            return 'Malformed request body';
        }

        $messages = [];
        /** @var ConstraintViolationInterface $violation */
        foreach ($previous->getViolations() as $violation) {
            $messages[] = sprintf('%s: %s', $violation->getPropertyPath(), $violation->getMessage());
        }

        return implode('; ', $messages);
    }
}
