<?php

declare(strict_types=1);

namespace App\GraphQL\Execution;

use Closure;
use GraphQL\Error\Error;
use Nuwave\Lighthouse\Execution\ErrorHandler;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Shows the reason of an `abort(4xx)` to the client, as the REST API does.
 *
 * Lighthouse masks unknown exceptions as "Internal server error", and Laravel does not report HTTP
 * exceptions, so without this nobody learns why the request was refused. A 5xx stays masked.
 */
final class HttpErrorHandler implements ErrorHandler
{
    /**
     * @return array<string, mixed>|null
     */
    public function __invoke(?Error $error, Closure $next): ?array
    {
        $exception = $error?->getPrevious();

        if ($error === null || ! $exception instanceof HttpExceptionInterface || $exception->getStatusCode() >= Response::HTTP_INTERNAL_SERVER_ERROR) {
            return $next($error);
        }

        $message = $exception->getMessage() !== '' ? $exception->getMessage() : (Response::$statusTexts[$exception->getStatusCode()] ?? 'Request refused');

        // An error without a previous exception is safe for the client.
        return $next(new Error($message, $error->getNodes(), $error->getSource(), $error->getPositions(), $error->getPath()));
    }
}
