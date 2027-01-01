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
 * Finish SSO logout only after the browser has reset its history on this origin.
 *
 * {@see FortifyServiceProvider} resolves the provider URL before invalidating the session.
 */
final class LogoutResponse implements LogoutResponseContract
{
    public const string END_SESSION_ATTRIBUTE = 'oidc.end_session_url';

    public const string PENDING_EXIT = 'oidc.pending_end_session_url';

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
            $request->session()->put(self::PENDING_EXIT, $endSessionUrl);
            $fallbackUrl = route('oidc.logout.prepare');
        }

        return $request->header('X-Inertia')
            ? Inertia::location($fallbackUrl)
            : redirect($fallbackUrl);
    }
}
