<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Enforce deactivation and session resets even when the session driver cannot delete sessions by user. */
final class EnsureActiveBrowserUserMiddleware
{
    /** The account's session version when this browser signed in; an operator reset changes it. */
    public const string SESSION_VERSION_KEY = 'auth.browser_session_version';

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user instanceof User && (! $user->is_active
            || $user->getRawOriginal('browser_session_version') !== $request->session()->get(self::SESSION_VERSION_KEY))) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();

            return $request->expectsJson() ? response()->json(['message' => __('Unauthenticated.')], 401) : redirect()->route('login');
        }

        return $next($request);
    }
}
