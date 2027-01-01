<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Support\WebAuthn;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Contracts\StepUpProductContract;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Data\StepUpFactorsData;
use Qiick\Access\Data\StepUpIdentityData;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\SsoOnlyModeService;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/** Adapts Externa accounts and their existing authenticators to shared identity confirmation. */
final readonly class IdentityConfirmationService implements StepUpProductContract
{
    public function __construct(
        private SensitiveIdentityActionService $actions,
        private IdentityConfirmationOidcService $oidc,
        private ProviderConfigurationRepositoryContract $providers,
        private SsoOnlyModeService $ssoOnly,
        private GenerateVerificationOptions $options,
        private VerifyPasskey $passkey,
    ) {}

    public function allowsBrowserSession(Request $request): bool
    {
        $user = $request->user('web');

        return $user instanceof User && $user->is_active;
    }

    public function action(Request $request, Authenticatable $user, ?string $reference): ?StepUpActionData
    {
        return $user instanceof User ? $this->actions->resolve($request, $user, $reference) : null;
    }

    public function factors(Request $request, Authenticatable $user): StepUpFactorsData
    {
        abort_unless($user instanceof User, 403);
        $live = User::query()->useWritePdo()->where('is_active', true)->findOrFail($user->id);
        $passkeyIds = array_values($live->passkeys()->useWritePdo()->orderBy('credential_id')->pluck('credential_id')->map(strval(...))->all());
        $identity = $this->providers->isEnabled()
            ? UserIdentity::query()->useWritePdo()->where('user_id', $user->id)->where('issuer', $this->providers->configuration()->issuer)->first()
            : null;
        $hasPassword = $live->getAuthPassword() !== null && $this->ssoOnly->canUseLocalLogin($live);
        $version = hash_hmac('sha256', serialize([
            $live->email, $live->getAuthPassword(), $hasPassword, $live->two_factor_secret,
            $live->two_factor_confirmed_at?->getTimestamp(), $identity?->issuer, $identity?->subject, $passkeyIds,
        ]), Crypt::getKey());

        return new StepUpFactorsData(
            credentialVersion: $version,
            hasPassword: $hasPassword,
            hasTotp: $live->hasEnabledTwoFactorAuthentication(),
            passkeyIds: $passkeyIds,
            webauthnHandle: rtrim(strtr(base64_encode($live->getPasskeyUserHandle()), '+/', '-_'), '='),
            issuer: $identity?->issuer,
            subject: $identity?->subject,
            isRecoveredSession: $request->hasSession() && (bool) $request->session()->get('identity_confirmation.recovered'),
            totpGeneration: $live->two_factor_secret === null ? null : hash_hmac('sha256', $live->two_factor_secret, Crypt::getKey()),
        );
    }

    public function verifiesPassword(Authenticatable $user, #[\SensitiveParameter] string $password): bool
    {
        return Auth::createUserProvider(config('auth.guards.web.provider'))?->validateCredentials($user, ['password' => $password]) ?? false;
    }

    public function totpReplayUntil(Authenticatable $user, #[\SensitiveParameter] string $code): ?int
    {
        if (! $user instanceof User || $user->two_factor_secret === null || preg_match('/\A[0-9]{6}\z/D', $code) !== 1) {
            return null;
        }

        $engine = new Google2FA;
        $window = (int) config('fortify-options.two-factor-authentication.window', $engine->getWindow());
        $seconds = $engine->getKeyRegeneration();
        $step = intdiv(now()->unix(), $seconds);
        $secret = Fortify::currentEncrypter()->decrypt($user->two_factor_secret);
        for ($candidate = $step + $window; $candidate >= $step - $window; $candidate--) {
            if ($engine->verifyKey($secret, $code, 0, $candidate)) {
                return ($candidate + $window + 1) * $seconds;
            }
        }

        return null;
    }

    public function passkeyOptions(Authenticatable $user): array
    {
        abort_unless($user instanceof User, 403);

        return WebAuthn::toBrowserArray(($this->options)($user));
    }

    public function verifiesPasskey(Authenticatable $user, #[\SensitiveParameter] array $assertion, array $options): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        try {
            $credential = WebAuthn::fromJson(json_encode($assertion, JSON_THROW_ON_ERROR), PublicKeyCredential::class);
            $challenge = WebAuthn::fromJson(json_encode($options, JSON_THROW_ON_ERROR), PublicKeyCredentialRequestOptions::class);
            ($this->passkey)($credential, $challenge, $user);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function consumeRecoveryCode(Authenticatable $user, #[\SensitiveParameter] string $code): bool
    {
        // A recovery code cannot authorize an administrative operation.
        return false;
    }

    public function identityProviderUrl(string $issuer, string $redirectUri, array $parameters): string
    {
        return $this->oidc->redirect($issuer, $parameters);
    }

    public function identityProviderClaims(string $issuer, string $redirectUri, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): ?StepUpIdentityData
    {
        return $this->oidc->claims($issuer, $code, $verifier);
    }

    public function acceptsIdentityAssurance(StepUpActionData $action, StepUpIdentityData $identity): bool
    {
        if (array_intersect(['mfa', 'hwk'], $identity->amr) !== []) {
            return true;
        }

        $issuerLevels = config('access.step_up.oidc_mfa_acr', []);
        $levels = is_array($issuerLevels) ? ($issuerLevels[$identity->issuer] ?? []) : [];

        return is_array($levels) && $identity->acr !== null && $identity->acr !== ''
            && in_array($identity->acr, $levels, true);
    }

    public function audit(Request $request, string $event, ?StepUpMethodEnum $method, ?bool $isBackupEligible = null, ?bool $isBackedUp = null): void
    {
        activity('auth')->causedBy($request->user('web'))->event($event)->withProperties([
            'method' => $method?->value,
            'is_backup_eligible' => $isBackupEligible,
            'is_backed_up' => $isBackedUp,
        ])->log('Identity confirmation');
    }

    public function notifySessionTerminated(Authenticatable $user): void
    {
        Inertia::clearHistory();

        if ($user instanceof User) {
            activity('auth')->causedBy($user)->event('identity_confirmation_session_ended')->log('Identity confirmation ended a browser session');
        }
    }
}
