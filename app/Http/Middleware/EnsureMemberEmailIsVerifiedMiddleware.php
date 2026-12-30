<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Api\ApiKeyOwnerLifecycleService;
use Closure;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\URL;

/** Keeps the legacy key-only exception out of application sessions. */
final class EnsureMemberEmailIsVerifiedMiddleware extends EnsureEmailIsVerified
{
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        $user = $request->user();

        if ($user instanceof User && $user->email_verified_at === null && app(ApiKeyOwnerLifecycleService::class)->isKeyOnlyOwner($user)) {
            return $request->expectsJson()
                ? abort(403, __('Your email address is not verified.'))
                : Redirect::guest(URL::route($redirectToRoute ?: 'verification.notice'));
        }

        if ($user instanceof User && $user->canAccessWithoutEmailVerification()) {
            return $next($request);
        }

        if ($user instanceof User && ! $user->hasVerifiedEmail()
            && $request->routeIs('passport.authorizations.approve', 'passport.authorizations.deny')) {
            abort(403, __('Your email address is not verified.'));
        }

        return parent::handle($request, $next, $redirectToRoute);
    }
}
