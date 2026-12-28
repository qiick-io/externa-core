<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireFactorConfirmationMiddleware;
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
    public function show(Request $request): Response|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $challenge = RequireFactorConfirmationMiddleware::challengeFor($request, $user, $request->query('challenge'));
        if ($challenge === null) {
            return redirect()->route('security.edit');
        }

        $canManagePasskeys = Features::canManagePasskeys();

        return Inertia::render('auth/confirm-password', [
            'canManagePasskeys' => $canManagePasskeys,
            'hasPasskeys' => $canManagePasskeys && $user->hasPasskeysEnabled(),
            'requiresCode' => true,
            // Without an authenticator app the password alone is not enough: only a passkey confirms.
            'isPasskeyOnly' => $user->two_factor_confirmed_at === null,
            'challenge' => $request->query('challenge'),
            'operation' => $challenge['operation'],
            'passkeyName' => $challenge['passkeyName'],
        ]);
    }

    public function store(ConfirmTwoFactorRequest $request, TwoFactorAuthenticationProvider $provider): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (RequireFactorConfirmationMiddleware::challengeFor($request, $user, $request->input('challenge')) === null) {
            throw ValidationException::withMessages(['code' => __('This confirmation expired. Start the change again.')]);
        }

        if ($user->two_factor_secret === null || $user->two_factor_confirmed_at === null
            || ! $provider->verify(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), $request->string('code')->toString())) {
            throw ValidationException::withMessages(['code' => __('The provided two factor authentication code was invalid.')]);
        }

        $request->session()->passwordConfirmed();
        RequireFactorConfirmationMiddleware::confirm($request, $user, $request->input('challenge'));

        return redirect()->intended(route('security.edit'));
    }
}
