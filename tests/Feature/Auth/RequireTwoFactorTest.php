<?php

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('project settings persist two factor required', function () {
    $this->seed(RoleSeeder::class);
    $user = grantProjectSettingsPermissions(User::factory()->withTwoFactor()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('project.security.update'), baseSecurityPayload([
            'two_factor_required' => true,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.security.edit'));

    expect(app(ProjectSettingsService::class)->security()->isTwoFactorRequired())->toBeTrue();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('project.security.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.two_factor_required', true)
        );
});

test('users without two factor are redirected when required', function () {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    app(SettingsRepositoryService::class)->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'two_factor_required',
        true,
    );

    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('notifications.index'))
        ->assertRedirect(route('security.edit'));
});

test('security and password routes stay reachable when two factor is required', function () {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    app(SettingsRepositoryService::class)->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'two_factor_required',
        true,
    );

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk();

    $this->actingAs($user)
        ->get(route('password.confirm'))
        ->assertOk();
});

test('users with two factor can use the app when required', function () {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    app(SettingsRepositoryService::class)->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'two_factor_required',
        true,
    );

    $user = User::factory()->withTwoFactor()->create();

    $this->actingAs($user)
        ->get(route('notifications.index'))
        ->assertOk();
});

test('two factor is not forced when the project setting is off', function () {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    app(SettingsRepositoryService::class)->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'two_factor_required',
        false,
    );

    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('notifications.index'))
        ->assertOk();
});
