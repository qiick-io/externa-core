<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** End browser sessions for accounts that can no longer sign in. */
final class EnsureActiveBrowserUserMiddleware
{
    public const string SESSION_VERSION_KEY = 'auth.browser_session_version';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');

        if ($user instanceof User && (! $user->is_active
            || $user->getRawOriginal('browser_session_version') !== $request->session()->get(self::SESSION_VERSION_KEY))) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();

            throw new AuthenticationException;
        }

        return $next($request);
    }
}
