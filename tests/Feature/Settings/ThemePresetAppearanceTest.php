<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\Settings\SettingsRepositoryService;
use App\Services\Settings\ThemePresetService;
use Database\Seeders\PermissionSeeder;
use Inertia\Testing\AssertableInertia;

function grantThemePresetPermissions(User $user): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-theme-preset-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanManageProjectSettings->value]);
    $user->syncRoles([$role]);

    return $user;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('appearance form defaults to ottanio preset and persists selection', function () {
    $user = grantThemePresetPermissions(User::factory()->create());

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/appearance')
            ->where('appearance.theme_preset', 'ottanio')
            ->has('appearance.theme_presets', 5)
            ->where('projectAppearance.themePreset', 'ottanio')
        );

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'theme_preset' => 'robbia',
            'project_color' => null,
            'project_color_dark' => null,
            'default_appearance' => 'system',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('appearance.edit'));

    $repository = app(SettingsRepositoryService::class);

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'theme_preset'))
        ->toBe('robbia');

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertSee('--primary: #AF3774', false)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('appearance.theme_preset', 'robbia')
            ->where('projectAppearance.themePreset', 'robbia')
            ->where('projectAppearance.themeCss.light.primary', '#AF3774')
            ->where('projectAppearance.aiOverrideApplied', false)
        );
});

test('custom brand hex overrides preset primary via brand CSS variables', function () {
    $user = grantThemePresetPermissions(User::factory()->create());

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'theme_preset' => 'indaco',
            'project_color' => '#0f172a',
            'project_color_dark' => '#38bdf8',
            'default_appearance' => 'light',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('appearance.edit'));

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertSee('--brand-primary: #0f172a', false)
        ->assertSee('--brand-primary-dark: #38bdf8', false)
        ->assertDontSee('--primary: #0f172a', false)
        ->assertSee('--sidebar-accent: #F7F8FF', false)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('projectAppearance.projectColor', '#0f172a')
            ->where('projectAppearance.themePreset', 'indaco')
            ->where('projectAppearance.themeCss.brandPrimary', '#0f172a')
            ->missing('projectAppearance.themeCss.light.primary')
        );
});

test('ametista preset renders teal AI CSS variables', function () {
    $user = grantThemePresetPermissions(User::factory()->create());

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'theme_preset' => 'ametista',
            'project_color' => null,
            'project_color_dark' => null,
            'default_appearance' => 'system',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertSee('--ai: #0E7C86', false)
        ->assertSee('--primary: #7E4BC0', false)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('projectAppearance.aiOverrideApplied', true)
            ->where('projectAppearance.themeCss.light.ai', '#0E7C86')
        );
});

test('violet-ish custom hex applies AI override on ottanio preset', function () {
    $user = grantThemePresetPermissions(User::factory()->create());

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'theme_preset' => 'ottanio',
            'project_color' => '#7F35BB',
            'project_color_dark' => null,
            'default_appearance' => 'system',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertSee('--brand-primary: #7F35BB', false)
        ->assertSee('--ai: #0E7C86', false)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('projectAppearance.aiOverrideApplied', true)
            ->where('projectAppearance.themeCss.light.ai', '#0E7C86')
        );
});

test('saving appearance keeps the stored preset when theme_preset is omitted', function () {
    $user = grantThemePresetPermissions(User::factory()->create());
    $repository = app(SettingsRepositoryService::class);

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'theme_preset' => 'ardesia',
            'default_appearance' => 'system',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'project_color' => null,
            'project_color_dark' => null,
            'default_appearance' => 'dark',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('appearance.edit'));

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'theme_preset'))
        ->toBe('ardesia')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'default_appearance'))
        ->toBe('dark');
});

test('first save without theme_preset stores the default preset', function () {
    $user = grantThemePresetPermissions(User::factory()->create());

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'default_appearance' => 'light',
        ])
        ->assertSessionHasNoErrors();

    expect(app(SettingsRepositoryService::class)->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'theme_preset'))
        ->toBe('ottanio');
});

test('an unknown theme_preset is rejected and the stored preset is kept', function () {
    $user = grantThemePresetPermissions(User::factory()->create());
    $repository = app(SettingsRepositoryService::class);

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'theme_preset' => 'indaco',
            'default_appearance' => 'system',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->from(route('appearance.edit'))
        ->put(route('appearance.update'), [
            'theme_preset' => 'neon',
            'default_appearance' => 'system',
        ])
        ->assertSessionHasErrors('theme_preset');

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'theme_preset'))
        ->toBe('indaco');
});

test('low-contrast brand colour falls back to the teal focus ring in dark mode', function () {
    $user = grantThemePresetPermissions(User::factory()->create());

    // #0F172A is ~1.1:1 on the dark background #0E171E but ~17:1 on white (#453).
    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'theme_preset' => 'ottanio',
            'project_color' => '#0F172A',
            'project_color_dark' => null,
            'default_appearance' => 'dark',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertSeeInOrder([':root {', '--ring: #0F172A;', '--sidebar-ring: #0F172A;', '.dark {'], false)
        ->assertSeeInOrder(['.dark {', '--ring: var(--color-teal-400);', '--sidebar-ring: var(--color-teal-400);'], false)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('projectAppearance.themeCss.light.ring', '#0F172A')
            ->where('projectAppearance.themeCss.dark.ring', 'var(--color-teal-400)')
        );
});

test('brand colours with at least 3:1 contrast are used as the focus ring', function () {
    $user = grantThemePresetPermissions(User::factory()->create());

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'theme_preset' => 'indaco',
            'project_color' => '#0f172a',
            'project_color_dark' => '#38bdf8',
            'default_appearance' => 'system',
        ])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertSeeInOrder(['.dark {', '--ring: #38bdf8;', '--sidebar-ring: #38bdf8;'], false)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('projectAppearance.themeCss.light.ring', '#0f172a')
            ->where('projectAppearance.themeCss.dark.ring', '#38bdf8')
        );
});

test('low-contrast light brand colour falls back to the teal focus ring in light mode', function () {
    $resolved = app(ThemePresetService::class)->resolve('ottanio', '#F5F5F5', '#38bdf8');

    expect($resolved['light']['ring'])->toBe('var(--color-teal-600)')
        ->and($resolved['light']['sidebar-ring'])->toBe('var(--color-teal-600)')
        ->and($resolved['dark']['ring'])->toBe('#38bdf8');
});

test('the former english slugs and the removed blue preset are rejected', function (string $formerSlug) {
    $user = grantThemePresetPermissions(User::factory()->create());

    $this->actingAs($user)
        ->from(route('appearance.edit'))
        ->put(route('appearance.update'), [
            'theme_preset' => $formerSlug,
            'default_appearance' => 'system',
        ])
        ->assertSessionHasErrors('theme_preset');
})->with(['teal', 'blue', 'indigo', 'violet', 'rose', 'slate']);
