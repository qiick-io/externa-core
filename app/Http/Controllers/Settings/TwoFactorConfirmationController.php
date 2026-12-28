<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireTwoFactorConfirmationMiddleware;
use App\Http\Requests\Settings\ConfirmTwoFactorRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;

/** Confirms the password and the authenticator before the authenticator itself is managed. */
final class TwoFactorConfirmationController extends Controller
{
    public function show(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $canManagePasskeys = Features::canManagePasskeys();

        return Inertia::render('auth/confirm-password', [
            'canManagePasskeys' => $canManagePasskeys,
            'hasPasskeys' => $canManagePasskeys && $user->hasPasskeysEnabled(),
            'requiresCode' => true,
        ]);
    }

    public function store(ConfirmTwoFactorRequest $request, TwoFactorAuthenticationProvider $provider): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->two_factor_secret === null
            || ! $provider->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $request->string('code')->toString())) {
            throw ValidationException::withMessages(['code' => __('The provided two factor authentication code was invalid.')]);
        }

        $request->session()->passwordConfirmed();
        $request->session()->put(RequireTwoFactorConfirmationMiddleware::SESSION_KEY, now()->getTimestamp());

        return redirect()->intended(route('security.edit'));
    }
}
