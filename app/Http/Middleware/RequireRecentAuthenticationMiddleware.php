<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\OidcSettingsRepositoryService;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fleet confirmation for Account → Sessions / Security, with a passwordless SSO path.
 *
 * Password accounts use Laravel's {@see RequirePassword} (confirm form / passkey).
 * SSO-only accounts (`password` null) cannot confirm a password: a recent IdP round trip
 * stamped as {@see self::SSO_AUTHENTICATED_AT_SESSION_KEY} counts instead. That key is
 * separate from Fortify's `auth.password_confirmed_at`, so opening Sessions never unlocks
 * 2FA or passkey routes. A missing or expired stamp sends the browser through SSO again
 * without logging out on GET (CSRF-safe); the OIDC callback writes the stamp.
 */
final class RequireRecentAuthenticationMiddleware
{
    /**
     * Session key written only by the OIDC callback (and the SSO 2FA completion path).
     * Must never be written by a plain password login or a remember-cookie recall.
     */
    public const string SSO_AUTHENTICATED_AT_SESSION_KEY = 'auth.sso_authenticated_at';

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
        $authenticatedAt = $request->session()->get(self::SSO_AUTHENTICATED_AT_SESSION_KEY);

        if (! is_int($authenticatedAt) || $authenticatedAt <= 0) {
            return $this->redirectToSsoReauthentication();
        }

        $age = Date::now()->unix() - $authenticatedAt;

        if ($age > $timeout) {
            return $this->redirectToSsoReauthentication();
        }

        return $next($request);
    }

    /**
     * Send the browser through the IdP again, keeping the session so a GET cannot CSRF-logout.
     * Uses the authenticated step-up route — never guest `oidc.redirect` / `login`, which bounce
     * a signed-in user home before they can reach the IdP.
     */
    private function redirectToSsoReauthentication(): Response
    {
        $oidc = app(OidcSettingsRepositoryService::class);
        $target = $oidc->isEnabled() ? route('oidc.step-up') : route('login');

        return redirect()->guest($target);
    }
}
