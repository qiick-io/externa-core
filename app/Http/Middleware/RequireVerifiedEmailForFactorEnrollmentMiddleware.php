<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Guard the Fortify enrollment endpoints even for accounts grandfathered for normal access. */
final class RequireVerifiedEmailForFactorEnrollmentMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs(
            'two-factor.enable',
            'two-factor.confirm',
            'two-factor.qr-code',
            'two-factor.secret-key',
            'passkey.registration-options',
            'passkey.store',
        )) {
            return $next($request);
        }

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        if (! $user->hasVerifiedEmail()) {
            return $request->expectsJson()
                ? abort(403, __('Your email address is not verified.'))
                : redirect()->route('verification.notice');
        }

        if ($request->isMethod('GET')) {
            return $next($request);
        }

        return $user->getConnection()->transaction(function () use ($user, $request, $next): Response {
            $currentUser = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            abort_unless($currentUser?->hasVerifiedEmail()
                && $currentUser->is_active
                && $currentUser->getRawOriginal('browser_session_version') === $request->session()->get(EnsureActiveBrowserUserMiddleware::SESSION_VERSION_KEY),
                403,
                __('Your email address is not verified.'),
            );

            return $next($request);
        });
    }
}
