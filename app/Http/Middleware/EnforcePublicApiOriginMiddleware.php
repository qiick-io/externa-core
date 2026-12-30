<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Api\ApiAuthenticationThrottleService;
use App\Services\Api\ApiKeyAuthenticatorService;
use App\Services\Api\PublicApiOriginService;
use App\Services\Settings\ProjectSettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * When project origin allowlist is active: browsers must match; non-browser calls need a valid API key.
 */
class EnforcePublicApiOriginMiddleware
{
    public function __construct(private readonly ApiAuthenticationThrottleService $authenticationThrottle) {}

    public function handle(Request $request, Closure $next): Response
    {
        $allowlist = app(ProjectSettingsService::class)->api()->publicApiAllowedOrigins();
        if ($allowlist === []) {
            return $next($request);
        }

        $originHeader = $request->headers->get('Origin');
        if (is_string($originHeader) && $originHeader !== '') {
            $origin = PublicApiOriginService::normalize($originHeader);
            if ($origin === null || ! in_array($origin, $allowlist, true)) {
                return response()->json(['message' => 'Origin not allowed.'], 403);
            }

            return $next($request);
        }

        $bearer = $request->bearerToken();
        if ($bearer !== null && $bearer !== '') {
            $this->authenticationThrottle->ensureCanAttempt($request);

            if ($this->isValidApiKey($bearer, (string) $request->ip())) {
                return $next($request);
            }

            $this->authenticationThrottle->recordFailure($request);
        }

        return response()->json(['message' => 'Origin required or API key.'], 403);
    }

    private function isValidApiKey(#[\SensitiveParameter] string $bearer, string $clientIp): bool
    {
        $apiKey = app(ApiKeyAuthenticatorService::class)->findByToken($bearer, $clientIp);

        return $apiKey !== null && $apiKey->isActive();
    }
}
