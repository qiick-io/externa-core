<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

/**
 * Instance → Auth & Security: shared password_policy enum + OIDC block stay aligned
 * with Excubia; Externa registration/domain fields remain product exceptions.
 */
test('authentication security form exposes shared password policy and oidc fields', function (): void {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->get(route('project.security.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/project/security')
            ->has('project.password_policy')
            ->has('project.login_max_attempts')
            ->has('project.two_factor_required')
            ->has('project.oidc_enabled')
            ->has('project.oidc_issuer')
            ->has('project.oidc_client_id')
            ->has('project.oidc_button_label')
            ->has('project.oidc_jit_provisioning')
            ->has('project.oidc_auto_link')
            ->has('project.oidc_only')
            // Externa product exceptions (registration / domains)
            ->has('project.registration_enabled')
            ->has('project.email_verification_required')
            ->has('project.allowed_domains')
            ->has('project.default_user_role'));
});

test('authentication security saves shared password policy and oidc toggle fields', function (): void {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.security.update'), baseSecurityPayload([
            'password_policy' => 'strong',
            'login_max_attempts' => 7,
            'two_factor_required' => false,
            'oidc_enabled' => false,
            'oidc_issuer' => null,
            'oidc_client_id' => null,
            'oidc_button_label' => 'Sign in with SSO',
            'oidc_jit_provisioning' => true,
            'oidc_auto_link' => true,
            'oidc_only' => false,
            'registration_enabled' => false,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.security.edit'));

    $repository = app(SettingsRepositoryService::class);

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'password_policy'))
        ->toBe('strong')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'login_max_attempts'))
        ->toBe(7)
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'oidc_enabled'))
        ->toBeFalse()
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'oidc_button_label'))
        ->toBe('Sign in with SSO')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'oidc_jit_provisioning'))
        ->toBeTrue()
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'oidc_auto_link'))
        ->toBeTrue()
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'registration_enabled'))
        ->toBeFalse();
});
