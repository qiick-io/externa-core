<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Reuse Fortify's confirmed identity for a short window on sensitive routes. */
final class RequireSensitiveConfirmationMiddleware
{
    public const int MAX_AGE_SECONDS = 300;

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('profile.update') && (! $request->has('email') || $request->input('email') === $request->user()?->email)) {
            return $next($request);
        }

        $now = now()->getTimestamp();
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
        if ($confirmedAt > 0 && $confirmedAt <= $now && $now - $confirmedAt <= self::MAX_AGE_SECONDS) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => __('Password confirmation required.')], 423);
        }

        return $request->isMethod('GET')
            ? redirect()->guest(route('password.confirm'))
            : redirect()->route('password.confirm', status: 303);
    }
}
