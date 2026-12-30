<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\IdentityConfirmationOidcService;
use App\Services\Settings\Project\ProjectSecuritySettingsService;
use Closure;
use Illuminate\Http\Request;
use Laravel\Fortify\Features;
use Symfony\Component\HttpFoundation\Response;

/**
 * When project settings require 2FA, redirect users who have not completed Fortify setup.
 *
 * Satisfied by confirmed TOTP or at least one registered passkey.
 */
class EnsureTwoFactorIsEnabledMiddleware
{
    /**
     * Routes needed to enroll (or leave) without a 2FA loop.
     *
     * @var list<string>
     */
    private const EXEMPT_ROUTE_NAMES = [
        'logout',
        'security.edit',
        'user-password.update',
        'profile.edit',
        'profile.update',
        'verification.notice',
        'verification.verify',
        'verification.send',
        'locale.update',
        'password.confirm',
        'password.confirmation',
        'password.confirm.store',
        // The identity-confirmation dialog of the exempt routes above.
        'access.step-up.begin',
        'access.step-up.verify',
        'access.step-up.callback',
        'identity-confirmation.result',
        'oidc.step-up',
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.disable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
        'passkey.registration-options',
        'passkey.store',
        'passkey.destroy',
    ];

    public function __construct(
        private readonly ProjectSecuritySettingsService $securitySettings,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Exempt first so enrollment endpoints never depend on ProjectSettings.
        if ($user === null || $this->isExempt($request)) {
            return $next($request);
        }

        if (! $this->securitySettings->isTwoFactorRequired()
            || ! Features::canManageTwoFactorAuthentication()
            || $user->hasEnabledTwoFactorAuthentication()
            || (Features::canManagePasskeys() && $user instanceof User && $user->canSignInWithPasskey() && $user->hasPasskeysEnabled())
        ) {
            return $next($request);
        }

        return $user instanceof User && ! $user->hasVerifiedEmail()
            ? redirect()->route('verification.notice')
            : redirect()->route('security.edit');
    }

    private function isExempt(Request $request): bool
    {
        $name = $request->route()?->getName();

        if ($name === null) {
            return false;
        }

        // The shared provider callback finishes a confirmation only for an attempt this session started.
        if ($name === 'oidc.callback') {
            return app(IdentityConfirmationOidcService::class)->hasPendingAttempt($request);
        }

        return in_array($name, self::EXEMPT_ROUTE_NAMES, true);
    }
}
