<?php

declare(strict_types=1);

namespace App\Services\Settings\Project;

use App\Services\Settings\ProjectSettingsService;
use App\Traits\NormalizesProjectSettingValuesTrait;
use Closure;
use Illuminate\Validation\Rules\Password;
use Qiick\Access\Enums\PasswordPolicyEnum;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Reads the Authentication & Security project settings: password policy, login
 * throttling, registration, required 2FA and the OIDC single sign-on client.
 *
 * Every value comes from the shared, memoized {@see ProjectSettingsService::raw()};
 * the OIDC client secret goes through {@see ProjectSettingsService::storedSecret()}.
 *
 * This area's keys of the stored bag are normalized here ({@see normalize()}),
 * and {@see ProjectSettingsService::raw()} composes them with the other areas.
 */
class ProjectSecuritySettingsService
{
    use NormalizesProjectSettingValuesTrait;

    public function __construct(
        private readonly ProjectSettingsService $projectSettings,
    ) {}

    public function isRegistrationEnabled(): bool
    {
        return (bool) $this->projectSettings->raw()['registration_enabled'];
    }

    public function isTwoFactorRequired(): bool
    {
        return (bool) $this->projectSettings->raw()['two_factor_required'];
    }

    public function defaultUserRole(): ?string
    {
        $role = $this->projectSettings->raw()['default_user_role'] ?? null;

        return is_string($role) && $role !== '' ? $role : null;
    }

    /**
     * @return list<string>
     */
    public function allowedDomains(): array
    {
        return $this->projectSettings->raw()['allowed_domains'];
    }

    public function loginMaxAttempts(): int
    {
        return max(1, (int) $this->projectSettings->raw()['login_max_attempts']);
    }

    /**
     * Always `strong`: a password can be the only factor (a user with a passkey and
     * no TOTP signs in with the password alone), so no shorter policy applies.
     */
    public function passwordPolicy(): string
    {
        return $this->projectSettings->raw()['password_policy'];
    }

    /** Have I Been Pwned range check (k-anonymity); off by default, as it calls an outside service. */
    public function isBreachCheckEnabled(): bool
    {
        return (bool) $this->projectSettings->raw()['breach_check'];
    }

    /**
     * The fleet password rule: length, common passwords and words of this app or the account,
     * plus the breach check when the operator turns it on.
     */
    public function passwordRule(): Password
    {
        $appName = $this->projectSettings->raw()['app_name'] ?? null;
        $rule = app(PasswordPolicyService::class)->rule(
            PasswordPolicyEnum::Strong,
            $this->isBreachCheckEnabled(),
            contextWords: is_string($appName) && $appName !== '' ? [$appName] : [],
        );

        // rules() replaces the list, so the rules of the policy are passed again.
        return $rule->rules([...$rule->appliedRules()['customRules'], function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && str_contains($value, "\0")) {
                $fail('validation.password.null_byte')->translate();
            }
        }]);
    }

    public function isOidcEnabled(): bool
    {
        return (bool) $this->projectSettings->raw()['oidc_enabled'];
    }

    public function oidcIssuer(): ?string
    {
        $issuer = $this->projectSettings->raw()['oidc_issuer'];

        return is_string($issuer) && $issuer !== '' ? $issuer : null;
    }

    public function oidcClientId(): ?string
    {
        $id = $this->projectSettings->raw()['oidc_client_id'];

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function oidcButtonLabel(): ?string
    {
        $label = $this->projectSettings->raw()['oidc_button_label'];

        return is_string($label) && trim($label) !== '' ? trim($label) : null;
    }

    public function isOidcJitProvisioningEnabled(): bool
    {
        return (bool) $this->projectSettings->raw()['oidc_jit_provisioning'];
    }

    /**
     * Link an SSO identity to an existing local user with the same verified email.
     * Off by default (package decision); existing SSO installs opt in via the upgrade migration.
     */
    public function isOidcAutoLinkEnabled(): bool
    {
        return (bool) $this->projectSettings->raw()['oidc_auto_link'];
    }

    /**
     * Hide the password form and refuse local logins except break-glass accounts.
     */
    public function isOidcOnlyEnabled(): bool
    {
        return (bool) $this->projectSettings->raw()['oidc_only'];
    }

    /**
     * True when OIDC is enabled and credentials are present (login CTA).
     */
    public function isOidcLoginAvailable(): bool
    {
        return $this->isOidcEnabled()
            && $this->oidcIssuer() !== null
            && $this->oidcClientId() !== null
            && $this->oidcClientSecret() !== null;
    }

    /**
     * Decrypted OIDC client secret, or null when unset/unreadable.
     */
    public function oidcClientSecret(): ?string
    {
        return $this->projectSettings->storedSecret('oidc_client_secret');
    }

    /**
     * Normalize the Authentication & Security keys (password, login, registration,
     * domains, OIDC) of a stored `project` bag. The OIDC secret stays ciphertext.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public function normalize(array $raw): array
    {

        $attempts = is_numeric($raw['login_max_attempts'] ?? null)
            ? (int) $raw['login_max_attempts']
            : 5;

        return [
            // A stored weak or medium value from 1.5 reads as strong; the row is not rewritten.
            'password_policy' => 'strong',
            // Off by default; a 1.5 install that saved strong (which ran the check) keeps it on.
            'breach_check' => array_key_exists('breach_check', $raw) && $raw['breach_check'] !== null
                ? (bool) $raw['breach_check']
                : ($raw['password_policy'] ?? null) === 'strong',
            'login_max_attempts' => max(1, min(100, $attempts)),
            'registration_enabled' => (bool) ($raw['registration_enabled'] ?? false),
            'default_user_role' => is_string($raw['default_user_role'] ?? null) && $raw['default_user_role'] !== ''
                ? $raw['default_user_role']
                : null,
            'email_verification_required' => (bool) ($raw['email_verification_required'] ?? false),
            'two_factor_required' => (bool) ($raw['two_factor_required'] ?? false),
            'allowed_domains' => $this->normalizeDomains($raw['allowed_domains'] ?? []),
            'oidc_enabled' => (bool) ($raw['oidc_enabled'] ?? false),
            'oidc_issuer' => $this->nullableUrl($raw['oidc_issuer'] ?? null),
            'oidc_client_id' => is_string($raw['oidc_client_id'] ?? null) && trim($raw['oidc_client_id']) !== ''
                ? trim($raw['oidc_client_id'])
                : null,
            'oidc_client_secret' => is_string($raw['oidc_client_secret'] ?? null)
                && $raw['oidc_client_secret'] !== ''
                ? $raw['oidc_client_secret']
                : null,
            'oidc_button_label' => is_string($raw['oidc_button_label'] ?? null) && trim($raw['oidc_button_label']) !== ''
                ? trim($raw['oidc_button_label'])
                : null,
            'oidc_jit_provisioning' => (bool) ($raw['oidc_jit_provisioning'] ?? false),
            'oidc_auto_link' => (bool) ($raw['oidc_auto_link'] ?? false),
            'oidc_only' => (bool) ($raw['oidc_only'] ?? false),
        ];
    }

    /**
     * @return list<string>
     */
    private function normalizeDomains(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\s,]+/', $value) ?: [];
        }

        if (! is_array($value)) {
            return [];
        }

        return collect($value)
            ->map(fn (mixed $domain): string => strtolower(trim((string) $domain)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
