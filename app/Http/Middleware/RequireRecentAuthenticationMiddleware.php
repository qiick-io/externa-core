<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fleet password confirmation for Account → Sessions / Security, with a passwordless path.
 *
 * Users who have a password use Laravel's {@see RequirePassword} (confirm form / passkey).
 * SSO-only users (`password` null) cannot confirm a password: a recent authentication
 * (`auth.password_confirmed_at`, set on login) counts instead. When that window has expired
 * they must sign in again within the confirmation timeout — never a permanent lock-out.
 */
final class RequireRecentAuthenticationMiddleware
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(
        Request $request,
        Closure $next,
        ?string $redirectToRoute = null,
        string|int|null $passwordTimeoutSeconds = null,
    ): Response {
        $user = $request->user();
        $timeout = (int) ($passwordTimeoutSeconds ?? config('auth.password_timeout', 10800));

        if ($user instanceof User && blank($user->getAuthPassword())) {
            return $this->handlePasswordless($request, $next, $timeout);
        }

        return app(RequirePassword::class)->handle(
            $request,
            $next,
            $redirectToRoute,
            $passwordTimeoutSeconds,
        );
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    private function handlePasswordless(Request $request, Closure $next, int $timeout): Response
    {
        $confirmedAt = $request->session()->get('auth.password_confirmed_at');

        // Existing SSO sessions from before this gate: treat the first hit as confirmed so
        // upgrade does not lock operators out mid-session.
        if (! is_int($confirmedAt) || $confirmedAt <= 0) {
            $request->session()->passwordConfirmed();
            $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at');
        }

        $age = Date::now()->unix() - $confirmedAt;

        if ($age > $timeout) {
            Auth::guard('web')->logout();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return redirect()->guest(route('login'));
        }

        return $next($request);
    }
}
