<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Enums\RoleEnum;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Settings\Concerns\LogsProjectSettingsUpdateTrait;
use App\Http\Requests\Settings\UpdateProjectSecuritySettingsRequest;
use App\Models\Role;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Authentication & security project settings.
 */
class ProjectSecuritySettingsController extends Controller
{
    use LogsProjectSettingsUpdateTrait;

    public function __construct(
        private readonly ProjectSettingsService $projectSettings,
        private readonly SettingsRepositoryService $settings,
    ) {}

    /**
     * Render the authentication & security settings form.
     */
    public function edit(): Response
    {
        $guard = config('auth.defaults.guard', 'web');

        return Inertia::render('settings/project/security', [
            'project' => $this->projectSettings->forEditOnly([
                'password_policy',
                'breach_check',
                'login_max_attempts',
                'registration_enabled',
                'default_user_role',
                'email_verification_required',
                'two_factor_required',
                'allowed_domains',
                'oidc_enabled',
                'oidc_issuer',
                'oidc_client_id',
                'oidc_client_secret_configured',
                'oidc_button_label',
                'oidc_jit_provisioning',
                'oidc_auto_link',
                'oidc_only',
            ]),
            'roles' => Role::query()
                ->where('guard_name', $guard)
                ->where('is_assignable', true)
                ->where('name', '!=', RoleEnum::SuperAdmin->value)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Role $role): array => [
                    'id' => $role->id,
                    'name' => $role->name,
                ])
                ->values()
                ->all(),
            'oidcCallbackUrl' => url('/auth/oidc/callback'),
            'oidcBackchannelLogoutUrl' => url('/auth/oidc/backchannel-logout'),
        ]);
    }

    /**
     * Persist authentication & security settings.
     */
    public function update(UpdateProjectSecuritySettingsRequest $request): RedirectResponse
    {
        $values = $request->projectValues();
        $wasBreachCheckEnabled = $this->projectSettings->security()->isBreachCheckEnabled();

        $this->settings->setMany(
            SettingsRepositoryService::SCOPE_PROJECT,
            'project',
            $values,
        );

        $this->logProjectSettingsUpdate(
            $request,
            'security',
            $values,
            ['oidc_client_secret'],
            // The breach check sends hash prefixes to an outside service: record when it changes.
            $values['breach_check'] === $wasBreachCheckEnabled
                ? []
                : ['breach_check' => ['old' => $wasBreachCheckEnabled, 'new' => $values['breach_check']]],
        );

        return to_route('project.security.edit');
    }
}
