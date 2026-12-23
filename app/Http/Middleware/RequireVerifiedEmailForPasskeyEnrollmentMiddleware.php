<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Guard the Fortify enrollment endpoints even for accounts grandfathered for normal access. */
final class RequireVerifiedEmailForPasskeyEnrollmentMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('passkey.registration-options', 'passkey.store')) {
            $user = $request->user();
            abort_unless($user instanceof User && $user->hasVerifiedEmail(), 403, __('Your email address is not verified.'));
        }

        return $next($request);
    }
}
