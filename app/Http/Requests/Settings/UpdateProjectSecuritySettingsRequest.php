<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\Auth\OidcBreakGlassPolicyService;
use App\Services\Settings\ProjectSettingsService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Qiick\Oidc\Data\ProviderConfigurationData;
use Qiick\Oidc\Exceptions\OidcException;
use Qiick\Oidc\Services\DiscoveryService;

/**
 * Validate authentication & security project settings (policy, registration, OIDC).
 */
class UpdateProjectSecuritySettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('configureAuthentication') ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $policies = config('settings.project.password_policies', ['strong']);
        $guard = config('auth.defaults.guard', 'web');

        return [
            'password_policy' => ['required', 'string', Rule::in($policies)],
            'breach_check' => ['required', 'boolean'],
            'login_max_attempts' => ['required', 'integer', 'min:1', 'max:100'],
            'registration_enabled' => ['required', 'boolean'],
            'default_user_role' => [
                'nullable',
                'string',
                Rule::exists('roles', 'name')->where(fn ($query) => $query
                    ->where('guard_name', $guard)
                    ->where('is_assignable', true)
                    ->where('name', '!=', RoleEnum::SuperAdmin->value)),
            ],
            'email_verification_required' => ['required', 'boolean'],
            'two_factor_required' => ['required', 'boolean'],
            'allowed_domains' => ['nullable', 'array'],
            'allowed_domains.*' => ['string', 'max:255'],
            'oidc_enabled' => ['required', 'boolean'],
            'oidc_issuer' => ['nullable', 'url', 'max:2048'],
            'oidc_client_id' => ['nullable', 'string', 'max:255'],
            'oidc_client_secret' => ['nullable', 'string', 'max:512'],
            'oidc_button_label' => ['nullable', 'string', 'max:64'],
            'oidc_jit_provisioning' => ['required', 'boolean'],
            'oidc_auto_link' => ['required', 'boolean'],
            'oidc_only' => ['required', 'boolean'],
        ];
    }

    /**
     * SSO-only mode needs at least one active break-glass super-admin (confirmed TOTP or a
     * passkey) so a down IdP never locks the owner out.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! filter_var($this->input('oidc_only'), FILTER_VALIDATE_BOOLEAN)) {
                return;
            }

            $breakGlassPolicy = app(OidcBreakGlassPolicyService::class);
            $hasBreakGlass = User::query()
                ->where('is_active', true)
                ->role(RoleEnum::SuperAdmin->value)
                ->get()
                ->contains(fn (User $user): bool => $breakGlassPolicy->isBreakGlassAccount($user));

            if (! $hasBreakGlass) {
                $validator->errors()->add(
                    'oidc_only',
                    __('SSO-only mode needs an active super-admin with confirmed two-factor authentication or a passkey.'),
                );
            }

            if ($validator->errors()->isEmpty()) {
                $this->validateIssuerAnswers($validator);
            }
        });
    }

    /**
     * Turning SSO-only mode on, or changing its issuer, needs a provider that answers: otherwise
     * everyone without a break-glass sign-in is locked out at once.
     */
    private function validateIssuerAnswers(Validator $validator): void
    {
        $issuer = $this->string('oidc_issuer')->trim()->toString();

        // The mode has no effect while SSO is off or incomplete.
        if (! $this->boolean('oidc_enabled') || $issuer === '') {
            return;
        }

        $settings = app(ProjectSettingsService::class)->security();

        // Other settings stay editable during an outage of the provider the mode already runs on.
        if ($settings->isOidcLoginAvailable() && $settings->isOidcOnlyEnabled() && $settings->oidcIssuer() === $issuer) {
            return;
        }

        $configuration = new ProviderConfigurationData($issuer, $this->string('oidc_client_id')->toString(), null, route('oidc.callback'), ['openid']);
        $discovery = app(DiscoveryService::class);

        try {
            $discovery->forget($configuration);
            $discovery->discover($configuration);
        } catch (OidcException) {
            $validator->errors()->add('oidc_issuer', __('The identity provider does not answer at this issuer URL. Save SSO without SSO-only mode, check it with “php artisan oidc:check”, then turn SSO-only mode on.'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function projectValues(): array
    {
        $validated = $this->validated();

        $domains = collect($validated['allowed_domains'] ?? [])
            ->map(fn (string $domain): string => strtolower(trim($domain)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'password_policy' => $validated['password_policy'],
            'breach_check' => (bool) $validated['breach_check'],
            'login_max_attempts' => (int) $validated['login_max_attempts'],
            'registration_enabled' => (bool) $validated['registration_enabled'],
            'default_user_role' => $validated['default_user_role'] ?? null,
            'email_verification_required' => (bool) $validated['email_verification_required'],
            'two_factor_required' => (bool) $validated['two_factor_required'],
            'allowed_domains' => $domains,
            'oidc_enabled' => (bool) $validated['oidc_enabled'],
            'oidc_issuer' => $validated['oidc_issuer'] ?? null,
            'oidc_client_id' => $validated['oidc_client_id'] ?? null,
            'oidc_button_label' => $validated['oidc_button_label'] ?? null,
            'oidc_jit_provisioning' => (bool) $validated['oidc_jit_provisioning'],
            'oidc_auto_link' => (bool) $validated['oidc_auto_link'],
            'oidc_only' => (bool) $validated['oidc_only'],
            ...$this->oidcClientSecretValue($validated),
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{oidc_client_secret?: string}
     */
    private function oidcClientSecretValue(array $validated): array
    {
        $secret = $validated['oidc_client_secret'] ?? null;
        if (! is_string($secret) || trim($secret) === '') {
            return [];
        }

        return [
            'oidc_client_secret' => ProjectSettingsService::encryptOidcClientSecret(trim($secret)),
        ];
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach ([
            'default_user_role',
            'oidc_issuer',
            'oidc_client_id',
            'oidc_client_secret',
            'oidc_button_label',
        ] as $field) {
            if ($this->has($field) && $this->input($field) === '') {
                $merge[$field] = null;
            }
        }

        foreach ([
            'registration_enabled',
            'email_verification_required',
            'two_factor_required',
            'oidc_enabled',
            'oidc_jit_provisioning',
            'oidc_auto_link',
            'oidc_only',
        ] as $boolField) {
            if ($this->has($boolField)) {
                $merge[$boolField] = filter_var($this->input($boolField), FILTER_VALIDATE_BOOLEAN);
            }
        }

        if ($this->has('allowed_domains') && is_string($this->input('allowed_domains'))) {
            $merge['allowed_domains'] = collect(preg_split('/[\s,]+/', (string) $this->input('allowed_domains')) ?: [])
                ->map(fn (string $domain): string => trim($domain))
                ->filter()
                ->values()
                ->all();
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }
}
