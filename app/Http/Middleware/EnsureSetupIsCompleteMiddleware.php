<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\SetupTokenService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers 404 until the first owner exists. OAuth clients register themselves without a sign-in,
 * and on an install nobody owns yet there is no one to use, see or remove such a client.
 */
class EnsureSetupIsCompleteMiddleware
{
    public function __construct(private readonly SetupTokenService $setup) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->setup->isClosed(), Response::HTTP_NOT_FOUND);

        return $next($request);
    }
}
