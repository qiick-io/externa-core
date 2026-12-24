<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Data\Api\ApiAccessData;
use App\Enums\RoleEnum;
use App\Exceptions\ApiKeyRejectedException;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Role;
use App\Services\Api\ApiAuthenticationThrottleService;
use App\Services\Api\ApiKeyAuthenticatorService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Qiick\Access\Contracts\TeamContextContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve public vs API-key actor for /api/v1 and bind ApiAccessData on the container.
 *
 * A Bearer token is judged by {@see ApiKeyAuthenticatorService} (the same checks and the same
 * RFC 6750 answers as MCP), then held to the key's `rate_limit_per_minute`.
 */
class ResolveApiAccessMiddleware
{
    public function __construct(
        private readonly ApiKeyAuthenticatorService $apiKeyAuthenticator,
        private readonly ApiAuthenticationThrottleService $authenticationThrottle,
        private readonly TeamContextContract $teams,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();

        if ($bearer !== null && $bearer !== '') {
            $access = $this->resolveFromApiKey($request, $bearer);
        } else {
            $access = $this->resolvePublic();
        }

        app()->instance(ApiAccessData::class, $access);
        $request->attributes->set('apiAccess', $access);
        $previousTeam = $this->teams->currentId();
        $requestTeam = $access->apiKey->organisation_id ?? Organisation::DEFAULT_ID;

        if ($requestTeam !== $previousTeam) {
            $this->teams->switchTo($requestTeam);
        }

        try {
            $response = $next($request);
            $this->addRateLimitHeaders($response, $access->apiKey);

            return $response;
        } finally {
            if ($requestTeam !== $previousTeam) {
                $this->teams->switchTo($previousTeam);
            }

            app()->forgetInstance(ApiAccessData::class);
        }
    }

    /** The headers describe the limit that runs out first, so a lower cost budget keeps its own. */
    private function addRateLimitHeaders(Response $response, ?ApiKey $apiKey): void
    {
        $limit = $apiKey === null ? 0 : $this->rateLimitFor($apiKey);

        if ($apiKey === null || $limit <= 0) {
            return;
        }

        $remaining = RateLimiter::remaining($this->rateKeyFor($apiKey), $limit);

        if ($remaining < (int) $response->headers->get('X-RateLimit-Remaining', (string) PHP_INT_MAX)) {
            $response->headers->set('X-RateLimit-Limit', (string) $limit);
            $response->headers->set('X-RateLimit-Remaining', (string) $remaining);
        }
    }

    /** Requests per minute; 0 is unlimited. */
    private function rateLimitFor(ApiKey $apiKey): int
    {
        return (int) ($apiKey->rate_limit_per_minute ?? config('api.default_rate_limit_per_minute', 60));
    }

    private function rateKeyFor(ApiKey $apiKey): string
    {
        return 'api-key:'.$apiKey->id;
    }

    private function resolvePublic(): ApiAccessData
    {
        $role = Role::query()
            ->where('name', RoleEnum::Public->value)
            ->where('organisation_id', Organisation::DEFAULT_ID)
            ->where('guard_name', config('auth.defaults.guard', 'web'))
            ->first();

        if ($role === null) {
            abort(503, __('Public API role is not configured.'));
        }

        return new ApiAccessData(actor: 'public', role: $role);
    }

    private function resolveFromApiKey(Request $request, string $bearer): ApiAccessData
    {
        $this->authenticationThrottle->ensureCanAttempt($request);

        try {
            $apiKey = $this->apiKeyAuthenticator->authenticate($request, $bearer);
        } catch (ApiKeyRejectedException $exception) {
            $this->authenticationThrottle->recordFailure($request);

            throw $exception;
        }

        $limit = $this->rateLimitFor($apiKey);

        if ($limit > 0) {
            $rateKey = $this->rateKeyFor($apiKey);
            if (RateLimiter::tooManyAttempts($rateKey, $limit)) {
                abort(429, __('API key rate limit exceeded.'), [
                    'Retry-After' => (string) max(1, RateLimiter::availableIn($rateKey)),
                    'X-RateLimit-Limit' => (string) $limit,
                    'X-RateLimit-Remaining' => '0',
                ]);
            }
            RateLimiter::hit($rateKey, 60);
        }

        /** @var Role $role checked by the authenticator */
        $role = $apiKey->role;

        return new ApiAccessData(actor: 'api_key', role: $role, apiKey: $apiKey);
    }
}
