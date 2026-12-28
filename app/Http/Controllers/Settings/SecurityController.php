<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireFactorConfirmationMiddleware;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use App\Services\Auth\SsoRelinkingService;
use App\Services\Settings\Project\ProjectSecuritySettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

/**
 * Manages password, two-factor, and passkey security settings for the authenticated user.
 */
class SecurityController extends Controller implements HasMiddleware
{
    public function __construct(
        private readonly ProjectSecuritySettingsService $securitySettings,
    ) {}

    /**
     * Register Fortify password-confirmation middleware when required for 2FA or passkeys.
     *
     * @return list<Middleware>
     */
    public static function middleware(): array
    {
        $confirmForTwoFactor = Features::canManageTwoFactorAuthentication()
            && Features::optionEnabled(Features::twoFactorAuthentication(), 'confirmPassword');

        $confirmForPasskeys = Features::canManagePasskeys()
            && Features::optionEnabled(Features::passkeys(), 'confirmPassword');

        return ($confirmForTwoFactor || $confirmForPasskeys)
            ? [new Middleware('password.confirm', only: ['edit'])]
            : [];
    }

    /**
     * Render the security settings page with two-factor and passkey state when enabled.
     */
    public function edit(TwoFactorAuthenticationRequest $request): Response
    {
        $user = $request->user();
        $canManageTwoFactor = Features::canManageTwoFactorAuthentication();
        $canManagePasskeys = Features::canManagePasskeys();
        $isTwoFactorRequired = $this->securitySettings->isTwoFactorRequired();
        $twoFactorEnabled = false;
        $hasPasskeys = false;

        $props = [
            'ssoLinkUrl' => $user instanceof User && $this->securitySettings->isOidcLoginAvailable()
                && app(SsoRelinkingService::class)->canStartSettingsLink($user, (string) $this->securitySettings->oidcIssuer())
                ? route('sso-link.start') : null,
            'canManageTwoFactor' => $canManageTwoFactor,
            'canManagePasskeys' => $canManagePasskeys,
            'isTwoFactorRequired' => $isTwoFactorRequired,
        ];

        if ($canManageTwoFactor) {
            // ponytail: do not call Fortify ensureStateIsValid() here.
            // It disables unfinished enrollment on any later security.edit in a
            // different Unix second (InteractsWithTwoFactorState), which races
            // Inertia redirects/prefetch and EnsureTwoFactorIsEnabledMiddleware while the
            // QR modal still shows the old secret — OTP then never verifies.
            // Abandoned secrets stay usable via Enable (no-op) + QR endpoints.
            $twoFactorEnabled = $user->hasEnabledTwoFactorAuthentication();
            $props['twoFactorEnabled'] = $twoFactorEnabled;
            $props['renewedRecoveryCodes'] = $request->session()->get(RequireFactorConfirmationMiddleware::RENEWED_CODES, []);
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        if ($canManagePasskeys) {
            $hasPasskeys = $user->hasPasskeysEnabled();
            $props['passkeys'] = $user->passkeys()
                ->latest()
                ->get(['id', 'name', 'created_at', 'last_used_at'])
                ->map(fn ($passkey) => [
                    'id' => $passkey->id,
                    'name' => $passkey->name,
                    'created_at' => $passkey->created_at?->toIso8601String(),
                    'last_used_at' => $passkey->last_used_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        // Banner: project requires MFA and this user has neither TOTP nor a passkey.
        $props['twoFactorEnforcedForUser'] = $canManageTwoFactor
            && $isTwoFactorRequired
            && ! $twoFactorEnabled
            && ! ($canManagePasskeys && $hasPasskeys);

        return Inertia::render('settings/security', $props);
    }

    /**
     * Update the authenticated user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $request->user()->update([
            'password' => $request->password,
        ]);

        return back();
    }
}
