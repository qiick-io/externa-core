<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Responses\LogoutResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Fortify;

/** Completes a pending provider logout after a same-origin Inertia page clears history. */
final class OidcLogoutController
{
    public function show(Request $request): Response|RedirectResponse
    {
        if (! $request->session()->has(LogoutResponse::PENDING_EXIT)) {
            return redirect(Fortify::redirects('logout', '/'));
        }

        Inertia::clearHistory();

        return Inertia::render('auth/oidc-logout');
    }

    /** Keep the provider URL, including its ID token hint, out of Inertia props and history. */
    public function redirect(Request $request): RedirectResponse
    {
        $endSessionUrl = $request->session()->pull(LogoutResponse::PENDING_EXIT);

        return is_string($endSessionUrl)
            ? redirect()->away($endSessionUrl)->header('Cache-Control', 'private, no-store')
            : redirect(Fortify::redirects('logout', '/'));
    }
}
