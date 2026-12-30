<?php

declare(strict_types=1);

use App\Enums\FileTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\ThemePresetEnum;
use App\Models\File;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Settings\ProjectAppearanceService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Inertia\Testing\AssertableInertia;

function grantAppearancePermissions(User $user, array $permissions): User
{
    $role = Role::query()->firstOrCreate([
        'name' => 'test-appearance-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions($permissions);
    $user->syncRoles([$role]);

    return $user;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('guests are redirected from appearance settings', function () {
    $this->get(route('appearance.edit'))->assertRedirect(route('login'));
});

test('shell uses cache-busted default favicons when project favicon unset', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('/favicon.ico?v=3', false)
        ->assertSee('/favicon.svg?v=3', false)
        ->assertSee('/apple-touch-icon.png?v=3', false);
});

test('users without permission receive 403 on appearance get and put', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertForbidden();

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'default_appearance' => 'dark',
        ])
        ->assertForbidden();
});

test('authorized users can view and update appearance settings', function () {
    $user = grantAppearancePermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $logo = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'logo.png',
        'path' => '/logo.png',
        'disk' => 'assets',
        'storage_path' => 'logo.png',
        'mime_type' => 'image/png',
    ]);

    $logoDark = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'logo-dark.png',
        'path' => '/logo-dark.png',
        'disk' => 'assets',
        'storage_path' => 'logo-dark.png',
        'mime_type' => 'image/png',
    ]);

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/appearance')
            ->has('appearance')
            ->where('appearance.default_appearance', 'system')
            ->where('appearance.project_logo_dark', null)
            ->where('appearance.project_color_dark', null)
        );

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'project_color' => '#112233',
            'project_color_dark' => '#aabbcc',
            'project_logo_id' => $logo->id,
            'project_logo_dark_id' => $logoDark->id,
            'public_favicon_id' => null,
            'default_appearance' => 'dark',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('appearance.edit'));

    $repository = app(SettingsRepositoryService::class);

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_color'))
        ->toBe('#112233')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_color_dark'))
        ->toBe('#aabbcc')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_logo'))
        ->toBe($logo->id)
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_logo_dark'))
        ->toBe($logoDark->id)
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'default_appearance'))
        ->toBe('dark');

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('appearance.project_color', '#112233')
            ->where('appearance.project_color_dark', '#aabbcc')
            ->where('appearance.default_appearance', 'dark')
            ->where('appearance.project_logo.id', $logo->id)
            ->where('appearance.project_logo_dark.id', $logoDark->id)
            ->where('projectAppearance.projectColor', '#112233')
            ->where('projectAppearance.projectColorDark', '#aabbcc')
            ->where('projectAppearance.primaryForeground', '#FFFFFF')
            ->where('projectAppearance.primaryForegroundDark', '#0E171E')
            ->where('projectAppearance.defaultAppearance', 'dark')
            ->where('projectAppearance.logoUrl', fn ($url) => is_string($url) && $url !== '')
            ->where('projectAppearance.logoDarkUrl', fn ($url) => is_string($url) && $url !== '')
            ->missing('projectAppearance.publicNote')
            ->missing('projectAppearance.backgroundUrl')
            ->missing('projectAppearance.foregroundUrl')
        );
});

test('light project color yields dark primary foreground in shared appearance', function () {
    $user = grantAppearancePermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'project_color' => '#f8fafc',
            'project_color_dark' => '#0f172a',
            'default_appearance' => 'light',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('appearance.edit'));

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('projectAppearance.projectColor', '#f8fafc')
            ->where('projectAppearance.projectColorDark', '#0f172a')
            ->where('projectAppearance.primaryForeground', '#0E171E')
            ->where('projectAppearance.primaryForegroundDark', '#FFFFFF')
        );
});

test('unset dark project color falls back to light brand', function () {
    $user = grantAppearancePermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'project_color' => '#334455',
            'project_color_dark' => null,
            'default_appearance' => 'system',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('appearance.edit'));

    $repository = app(SettingsRepositoryService::class);

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_color_dark'))
        ->toBeNull();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('appearance.project_color', '#334455')
            ->where('appearance.project_color_dark', null)
            ->where('projectAppearance.projectColor', '#334455')
            ->where('projectAppearance.projectColorDark', '#334455')
        );
});

test('dark project logo is optional when updating appearance', function () {
    $user = grantAppearancePermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $logo = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'logo-only.png',
        'path' => '/logo-only.png',
        'disk' => 'assets',
        'storage_path' => 'logo-only.png',
        'mime_type' => 'image/png',
    ]);

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'project_color' => '#abcdef',
            'project_logo_id' => $logo->id,
            'project_logo_dark_id' => null,
            'public_favicon_id' => null,
            'default_appearance' => 'light',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('appearance.edit'));

    $repository = app(SettingsRepositoryService::class);

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_logo'))
        ->toBe($logo->id)
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_logo_dark'))
        ->toBeNull();

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('appearance.project_logo.id', $logo->id)
            ->where('appearance.project_logo_dark', null)
            ->where('projectAppearance.logoDarkUrl', null)
        );
});

test('appearance save keeps an unchanged legacy SVG logo assignment', function () {
    $user = grantAppearancePermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $logo = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'legacy-logo.svg',
        'path' => '/legacy-logo.svg',
        'disk' => 'assets',
        'storage_path' => 'legacy-logo.svg',
        'mime_type' => 'image/svg+xml',
    ]);

    $repository = app(SettingsRepositoryService::class);
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_logo', $logo->id);

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'project_color' => '#112233',
            'project_logo_id' => $logo->id,
            'project_logo_dark_id' => null,
            'public_favicon_id' => null,
            'default_appearance' => 'dark',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('appearance.edit'));

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_logo'))
        ->toBe($logo->id)
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'default_appearance'))
        ->toBe('dark');
});

test('appearance save rejects a new SVG logo assignment', function () {
    $user = grantAppearancePermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $logo = File::query()->create([
        'type' => FileTypeEnum::File,
        'name' => 'new-logo.svg',
        'path' => '/new-logo.svg',
        'disk' => 'assets',
        'storage_path' => 'new-logo.svg',
        'mime_type' => 'image/svg+xml',
        'extension' => 'svg',
    ]);

    $this->actingAs($user)
        ->put(route('appearance.update'), [
            'project_color' => '#112233',
            'project_logo_id' => $logo->id,
            'project_logo_dark_id' => null,
            'public_favicon_id' => null,
            'default_appearance' => 'dark',
        ])
        ->assertSessionHasErrors('project_logo_id');

    expect(app(SettingsRepositoryService::class)->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_logo'))
        ->toBeNull();
});

test('settings repository isolates project and user scopes', function () {
    $user = User::factory()->create();
    $repository = app(SettingsRepositoryService::class);

    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_color', '#111111');
    $repository->set(SettingsRepositoryService::SCOPE_USER, 'appearance', 'project_color', '#222222', $user->id);

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_color'))
        ->toBe('#111111')
        ->and($repository->get(SettingsRepositoryService::SCOPE_USER, 'appearance', 'project_color', $user->id))
        ->toBe('#222222')
        ->and(Setting::query()->count())
        ->toBe(2);
});

test('shell emits light and dark brand vars without lightening primary', function () {
    $user = grantAppearancePermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $repository = app(SettingsRepositoryService::class);
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_color', '#0f172a');
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'appearance', 'project_color_dark', '#38bdf8');

    $this->actingAs($user)
        ->get(route('appearance.edit'))
        ->assertOk()
        ->assertSee('--brand-primary: #0f172a', false)
        ->assertSee('--brand-primary-dark: #38bdf8', false)
        ->assertSee('--brand-primary-foreground:', false)
        ->assertSee('--brand-primary-dark-foreground:', false)
        ->assertDontSee('--primary: #0f172a', false)
        ->assertDontSee('max(0.85, l)', false);
});

test('branding settings reject newly selected non-raster or mismatched file records', function (string $extension, string $mime): void {
    $user = grantAppearancePermissions(User::factory()->create(), [PermissionEnum::CanManageProjectSettings->value]);
    $file = File::factory()->create([
        'name' => 'brand.'.$extension,
        'storage_path' => 'brand.'.$extension,
        'extension' => $extension,
        'mime_type' => $mime,
    ]);

    $this->actingAs($user)->put(route('appearance.update'), [
        'theme_preset' => ThemePresetEnum::default()->value,
        'default_appearance' => 'system',
        'project_logo_id' => $file->id,
        'project_logo_dark_id' => $file->id,
        'public_favicon_id' => $file->id,
    ])->assertSessionHasErrors(['project_logo_id', 'project_logo_dark_id', 'public_favicon_id']);
})->with([
    'SVG' => ['svg', 'image/svg+xml'],
    'SVG with raster suffix' => ['png', 'image/svg+xml'],
    'compressed SVG' => ['svgz', 'application/gzip'],
    'raster MIME with SVG suffix' => ['svg', 'image/png'],
    'GIF' => ['gif', 'image/gif'],
    'HTML with raster suffix' => ['png', 'text/html'],
]);

test('legacy branding ids round-trip without exposing SVG URLs and can be replaced', function (): void {
    $admin = grantAppearancePermissions(User::factory()->create(), [PermissionEnum::CanManageProjectSettings->value]);
    $legacy = File::factory()->public()->create([
        'name' => 'legacy.svg',
        'storage_path' => 'legacy.svg',
        'extension' => 'svg',
        'mime_type' => 'image/svg+xml',
    ]);
    $icon = File::factory()->public()->create([
        'name' => 'brand.ico',
        'storage_path' => 'brand.ico',
        'extension' => 'ico',
        'mime_type' => 'image/vnd.microsoft.icon',
    ]);
    $settings = app(SettingsRepositoryService::class);
    $scope = SettingsRepositoryService::SCOPE_PROJECT;
    $settings->setMany($scope, 'appearance', [
        'project_logo' => $legacy->id,
        'project_logo_dark' => $legacy->id,
        'public_favicon' => $legacy->id,
    ]);

    $this->get(route('login'))->assertOk()->assertSee('/favicon.ico?v=3', false)->assertDontSee('legacy.svg', false);
    $this->actingAs($admin)->get(route('appearance.edit'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('appearance.project_logo.id', $legacy->id)
        ->where('appearance.project_logo.url', null)
        ->where('projectAppearance.logoUrl', null)
        ->where('projectAppearance.logoDarkUrl', null)
        ->where('projectAppearance.faviconUrl', null));

    $payload = [
        'theme_preset' => ThemePresetEnum::default()->value,
        'default_appearance' => 'dark',
        'project_logo_id' => $legacy->id,
        'project_logo_dark_id' => $legacy->id,
        'public_favicon_id' => $legacy->id,
    ];
    $this->put(route('appearance.update'), $payload)->assertSessionHasNoErrors();
    expect($settings->get($scope, 'appearance', 'project_logo'))->toBe($legacy->id)
        ->and($settings->get($scope, 'appearance', 'default_appearance'))->toBe('dark')
        ->and(app(ProjectAppearanceService::class)->forMail()['logoUrl'])->toContain('/apple-touch-icon.png');

    $this->put(route('appearance.update'), [...$payload, 'public_favicon_id' => $icon->id])->assertSessionHasNoErrors();
    expect(app(ProjectAppearanceService::class)->shared()['faviconUrl'])->toEndWith('brand.ico');
});
