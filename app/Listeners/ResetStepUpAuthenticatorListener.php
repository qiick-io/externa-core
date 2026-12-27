<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Passkey;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;
use Qiick\Oidc\Services\IdentitySessionService;

/** Clears a step-up lockout when the browser proves the same factor outside step-up. */
final class ResetStepUpAuthenticatorListener
{
    private const string VERIFIED_PASSKEY = 'identity_confirmation.sign_in_passkey';

    private const string VERIFIED_RECOVERY_USER = 'identity_confirmation.sign_in_recovery_user';

    public function handlePasskeyVerified(PasskeyVerified $event): void
    {
        if (request()->routeIs('passkey.login')) {
            request()->attributes->set(self::VERIFIED_PASSKEY, $event->passkey);
        }
    }

    public function handleRecoveryCodeReplaced(RecoveryCodeReplaced $event): void
    {
        if ($event->user instanceof User && request()->routeIs('two-factor.login.store')) {
            request()->attributes->set(self::VERIFIED_RECOVERY_USER, (string) $event->user->id);
        }
    }

    public function handleLogin(Login $event): void
    {
        $request = request();

        if (config('access.step_up.enabled') !== true || $event->guard !== 'web' || ! $event->user instanceof User
            || ! $request->hasSession() || ! $request->routeIs('login.store', 'passkey.login', 'two-factor.login.store')
            || Auth::guard('web')->viaRemember()) {
            return;
        }

        $userId = (string) $event->user->id;
        $stepUp = app(StepUpService::class);

        if ($request->routeIs('passkey.login')) {
            $passkey = $request->attributes->get(self::VERIFIED_PASSKEY);
            if ($passkey instanceof Passkey && (string) $passkey->user_id === $userId) {
                $stepUp->resetAuthenticator($userId, StepUpMethodEnum::Passkey, $passkey->credential_id);
            }

            return;
        }

        if ($request->routeIs('login.store')) {
            $stepUp->resetAuthenticator($userId, StepUpMethodEnum::Password);

            return;
        }

        // SSO can start the same Fortify challenge without proving the local password.
        $hasVerifiedPassword = ! $request->session()->has(IdentitySessionService::SESSION_KEY)
            && ! $request->session()->has(IdentitySessionService::PENDING_SESSION_KEY);
        $hasUsedRecoveryCode = $request->attributes->get(self::VERIFIED_RECOVERY_USER) === $userId;

        if ($hasUsedRecoveryCode && $hasVerifiedPassword) {
            $stepUp->resetAuthenticator($userId, StepUpMethodEnum::Password);
        }

        $method = match (true) {
            $hasUsedRecoveryCode => StepUpMethodEnum::RecoveryCode,
            $hasVerifiedPassword => StepUpMethodEnum::PasswordAndTotp,
            default => StepUpMethodEnum::Totp,
        };
        $stepUp->resetAuthenticator($userId, $method);
    }

    public function handleTotpConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        if (config('access.step_up.enabled') !== true || ! $event->user instanceof User) {
            return;
        }

        $userId = (string) $event->user->id;

        // Enrollment can hold the user row. Clear Access state after the enrollment commits.
        $event->user->getConnection()->afterCommit(
            static fn () => app(StepUpService::class)->resetAuthenticator($userId, StepUpMethodEnum::Totp),
        );
    }
}
