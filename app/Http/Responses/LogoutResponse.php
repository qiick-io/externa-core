<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Providers\FortifyServiceProvider;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fortify logout response that finishes an SSO session at the IdP when one is pending.
 *
 * {@see FortifyServiceProvider} stores the RP-initiated logout URL on the request before the
 * session is invalidated. The user menu posts logout through Inertia, which cannot follow a
 * cross-origin redirect: Inertia requests get {@see Inertia::location()} (full document visit),
 * plain requests get a normal redirect.
 */
final class LogoutResponse implements LogoutResponseContract
{
    public const string END_SESSION_ATTRIBUTE = 'oidc.end_session_url';

    /**
     * {@inheritdoc}
     */
    public function toResponse($request): Response
    {
        Inertia::clearHistory();

        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return new JsonResponse('', 204);
        }

        $endSessionUrl = $request->attributes->get(self::END_SESSION_ATTRIBUTE);
        $fallbackUrl = Fortify::redirects('logout', '/');

        if (is_string($endSessionUrl) && $endSessionUrl !== '') {
            return $request->header('X-Inertia')
                ? Inertia::location($endSessionUrl)
                : redirect()->away($endSessionUrl);
        }

        return $request->header('X-Inertia')
            ? Inertia::location($fallbackUrl)
            : redirect($fallbackUrl);
    }
}
