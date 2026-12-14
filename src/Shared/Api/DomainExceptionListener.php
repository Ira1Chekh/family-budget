<?php

declare(strict_types=1);

namespace App\Shared\Api;

use App\Shared\Exception\DomainException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The single error mapping for all bounded contexts: turns business-rule failures (exceptions marked with
 * App\Shared\Exception\DomainException) into a JSON error response { "error": "<code>", "message": "<text>" }.
 * The status comes from the exception code (e.g. 400 invalid input, 404 not found, 409 concurrency conflict,
 * 422 business rule). Any other exception is left to Symfony and stays a 500.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION)]
final class DomainExceptionListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if (!$exception instanceof DomainException) {
            return;
        }

        $code = $exception->getCode();
        // A domain exception is always the client's problem; fall back to 422 if the code is not a 4xx status
        $status = is_int($code) && $code >= 400 && $code < 500 ? $code : Response::HTTP_UNPROCESSABLE_ENTITY;

        $event->setResponse(new JsonResponse(
            ['error' => $exception->errorCode(), 'message' => $exception->getMessage()],
            $status,
        ));
    }
}
