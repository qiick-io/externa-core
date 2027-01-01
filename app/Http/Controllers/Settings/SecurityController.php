<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Models\User;
use App\Services\Auth\SsoRelinkingService;
use App\Services\Settings\Project\ProjectSecuritySettingsService;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

/**
 * Manages password, two-factor, and passkey security settings for the authenticated user.
 *
 * Route middleware {@see RequirePassword} gates `edit`
 * (fleet Account → Security). Password updates keep their own current-password check.
 */
class SecurityController extends Controller
{
    public function __construct(
        private readonly ProjectSecuritySettingsService $securitySettings,
    ) {}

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
            'password' => Hash::make($request->string('password')->toString()),
        ]);
        Inertia::clearHistory();

        return back();
    }
}
