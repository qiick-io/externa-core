<?php

declare(strict_types=1);

namespace App\Services\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Account for failed credential checks across API entry points without limiting successful keys. */
final class ApiAuthenticationThrottleService
{
    private const int FAILURES_PER_MINUTE = 60;

    public function ensureCanAttempt(Request $request): void
    {
        $key = $this->key($request);
        if (RateLimiter::tooManyAttempts($key, self::FAILURES_PER_MINUTE)) {
            abort(429, __('Too many failed API authentication attempts.'), [
                'Retry-After' => (string) RateLimiter::availableIn($key),
            ]);
        }
    }

    public function recordFailure(Request $request): void
    {
        RateLimiter::hit($this->key($request));
    }

    private function key(Request $request): string
    {
        return 'api-auth-failures:'.$request->ip();
    }
}
