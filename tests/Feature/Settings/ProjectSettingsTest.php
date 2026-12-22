<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->confirmSensitiveRequests();
    $this->withoutVite();
});

test('guests are redirected from project settings', function () {
    $this->get(route('project.edit'))->assertRedirect(route('login'));
});

test('users without permission receive 403 on project get and put', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('project.edit'))
        ->assertForbidden();

    $this->actingAs($user)
        ->put(route('project.update'), baseProjectPayload())
        ->assertForbidden();
});

test('renames the installation organisation without replacing it', function (): void {
    $manager = grantProjectSettingsPermissions(User::factory()->create(), [PermissionEnum::CanManageProjectSettings->value]);
    $this->actingAs($manager)->put(route('project.update'), baseProjectPayload(['organisation_name' => 'Renamed Studio']))
        ->assertRedirect(route('project.edit'));
    $this->actingAs($manager)->put(route('project.update'), baseProjectPayload())
        ->assertRedirect(route('project.edit'));

    $this->assertDatabaseHas('organisations', ['id' => Organisation::DEFAULT_ID, 'name' => 'Renamed Studio']);
    $this->actingAs($manager)->get(route('project.edit'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('organisationName', 'Renamed Studio'));
});

test('authorized users can view and update project settings', function () {
    $user = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);

    $role = Role::query()->firstOrCreate([
        'name' => 'member',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);

    $this->actingAs($user)
        ->get(route('project.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/project')
            ->has('project')
            ->where('project.app_name', null)
            ->where('project.name', null)
        );

    $this->actingAs($user)
        ->get(route('project.files.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/project/files')
            ->has('transformFits')
            ->has('transformFormats')
            ->where('project.preset_transformations.0.key', 'thumbnail')
            ->where('project.files_max_upload_bytes', null)
            ->where('project.chat_max_upload_bytes', 25 * 1024 * 1024)
        );

    $this->actingAs($user)
        ->get(route('project.content.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.revision_retention_count', null)
            ->where('project.revision_retention_days', null)
        );

    $this->actingAs($user)
        ->get(route('project.security.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.registration_enabled', false)
        );

    $this->actingAs($user)
        ->get(route('project.localization.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.default_language', 'en')
        );

    $modules = config('settings.project.defaults.sidebar_modules');
    $modules[2]['enabled'] = false; // files (ai=0, dashboard=1, files=2)
    $presets = sampleTransformPresets();

    $this->actingAs($user)
        ->put(route('project.update'), baseProjectPayload([
            'app_name' => 'Externa HQ',
            'description' => 'Project description',
            'url' => 'https://example.com',
            'report_issue_url' => 'https://example.com/issues',
            'report_bug_url' => 'https://example.com/bugs',
            'report_error_url' => null,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.edit'));

    $this->actingAs($user)
        ->put(route('project.localization.update'), baseLocalizationPayload([
            'default_language' => 'it',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.localization.edit'));

    $this->actingAs($user)
        ->put(route('appearance.sidebar.update'), baseSidebarPayload([
            'sidebar_modules' => $modules,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('appearance.sidebar.edit'));

    $this->actingAs($user)
        ->put(route('project.security.update'), baseSecurityPayload([
            'password_policy' => 'strong',
            'login_max_attempts' => 8,
            'registration_enabled' => false,
            'default_user_role' => $role->name,
            'email_verification_required' => true,
            'allowed_domains' => ['example.com', 'qiick.io'],
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.security.edit'));

    $this->actingAs($user)
        ->put(route('project.api.update'), baseApiPayload([
            'public_api_allowed_origins' => ['https://www.example.com', 'https://app.example.com'],
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.api.edit'));

    $this->actingAs($user)
        ->put(route('project.files.update'), baseFilesPayload([
            'allowed_transformations' => ['thumbnail'],
            'preset_transformations' => $presets,
            'files_max_upload_bytes' => 20 * 1024 * 1024,
            'chat_max_upload_bytes' => 15 * 1024 * 1024,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.files.edit'));

    $this->actingAs($user)
        ->put(route('project.content.update'), baseContentPayload([
            'revision_retention_count' => 50,
            'revision_retention_days' => 90,
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.content.edit'));

    $repository = app(SettingsRepositoryService::class);

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'app_name'))
        ->toBe('Externa HQ')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'name'))
        ->toBe('Externa HQ')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'default_language'))
        ->toBe('it')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'registration_enabled'))
        ->toBeFalse()
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'password_policy'))
        ->toBe('strong')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'login_max_attempts'))
        ->toBe(8)
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'default_user_role'))
        ->toBe('member')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'preset_transformations'))
        ->toEqual($presets)
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'public_api_allowed_origins'))
        ->toBe(['https://www.example.com', 'https://app.example.com'])
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'revision_retention_count'))
        ->toBe(50)
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'revision_retention_days'))
        ->toBe(90)
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'files_max_upload_bytes'))
        ->toBe(20 * 1024 * 1024)
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'chat_max_upload_bytes'))
        ->toBe(15 * 1024 * 1024);

    $project = app(ProjectSettingsService::class);
    expect($project->files()->maxTransformSize())->toBe(800)
        ->and($project->files()->transformPreset('hero')['fit'])->toBe('cover')
        ->and($project->security()->passwordPolicy())->toBe('strong')
        ->and($project->content()->revisionRetentionCount())->toBe(50)
        ->and($project->content()->revisionRetentionDays())->toBe(90)
        ->and($project->files()->filesMaxUploadBytes())->toBe(20 * 1024 * 1024)
        ->and($project->files()->chatMaxUploadBytes())->toBe(15 * 1024 * 1024);

    $this->actingAs($user)
        ->get(route('project.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.app_name', 'Externa HQ')
            ->where('project.name', 'Externa HQ')
            ->where('name', 'Externa HQ')
            ->where('projectSettings.name', 'Externa HQ')
            ->where('projectSettings.isRegistrationEnabled', false)
            ->where('projectSettings.reportIssueUrl', 'https://example.com/issues')
        );

    $this->actingAs($user)
        ->get(route('project.localization.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.default_language', 'it')
        );

    $this->actingAs($user)
        ->get(route('project.files.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.preset_transformations.1.key', 'hero')
            ->where('project.preset_transformations.1.format', 'webp')
        );
});

test('legacy bare preset sizes are normalized into structured presets', function () {
    $repository = app(SettingsRepositoryService::class);
    $repository->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'preset_transformations' => [64, 128],
    ]);

    $presets = app(ProjectSettingsService::class)->files()->presetTransformations();

    expect($presets)->toHaveCount(2)
        ->and($presets[0]['key'])->toBe('size-64')
        ->and($presets[0]['width'])->toBe(64)
        ->and($presets[0]['fit'])->toBe('contain')
        ->and($presets[1]['key'])->toBe('size-128');
});

test('ai sidebar module stays pinned first and locked', function () {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $modules = config('settings.project.defaults.sidebar_modules');
    // Attempt to put files first and unlock/disable ai
    $modules = [
        ['id' => 'files', 'enabled' => true, 'locked' => false],
        ['id' => 'ai', 'enabled' => false, 'locked' => false],
        ['id' => 'dashboard', 'enabled' => true, 'locked' => true],
        ...array_values(array_filter(
            $modules,
            fn (array $module): bool => ! in_array($module['id'], ['ai', 'dashboard', 'files'], true),
        )),
    ];

    $this->actingAs($user)
        ->put(route('appearance.sidebar.update'), baseSidebarPayload([
            'sidebar_modules' => $modules,
        ]))
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->get(route('appearance.sidebar.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.sidebar_modules.0.id', 'ai')
            ->where('project.sidebar_modules.0.enabled', true)
            ->where('project.sidebar_modules.0.locked', true)
            ->where('projectSettings.sidebarModules.0.id', 'ai')
            ->where(
                'project.sidebar_modules',
                fn ($modules): bool => collect($modules)->contains(
                    fn (array $module): bool => $module['id'] === 'settings'
                        && $module['enabled'] === true
                        && $module['locked'] === false,
                ),
            )
        );
});

test('telegram bot token must look like a BotFather token', function () {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.integrations.update'), baseIntegrationsPayload([
            'notifier_telegram_bot_token' => 'BitelifeBot',
            'notifier_telegram_chat_id' => '-1001234567890',
        ]))
        ->assertSessionHasErrors('notifier_telegram_bot_token');

    $this->actingAs($user)
        ->put(route('project.integrations.update'), baseIntegrationsPayload([
            'notifier_telegram_bot_token' => '123456789:AAExampleToken_Value-1',
            'notifier_telegram_chat_id' => '-1001234567890',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.integrations.edit'));

    expect(app(ProjectSettingsService::class)->integrations()->notifierTelegramBotToken())
        ->toBe('123456789:AAExampleToken_Value-1');
});

test('telegram notifier test surfaces bot api errors immediately', function () {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $repository = app(SettingsRepositoryService::class);
    $repository->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'notifier_telegram_bot_token',
        ProjectSettingsService::encryptNotifierTelegramBotToken('123456:ABC'),
    );
    $repository->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'notifier_telegram_chat_id',
        '-100123',
    );

    Http::fake([
        'api.telegram.org/*' => Http::response([
            'ok' => false,
            'error_code' => 404,
            'description' => 'Not Found',
        ], 404),
    ]);

    $this->actingAs($user)
        ->post(route('project.integrations.telegram-notifier-test'))
        ->assertRedirect(route('project.integrations.edit'))
        ->assertSessionHas('error');

    expect(session('error'))->toContain('Not Found');
});

test('telegram notifier test reports success when bot api accepts the message', function () {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $repository = app(SettingsRepositoryService::class);
    $repository->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'notifier_telegram_bot_token',
        ProjectSettingsService::encryptNotifierTelegramBotToken('123456:ABC'),
    );
    $repository->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'notifier_telegram_chat_id',
        '-100123',
    );

    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    $this->actingAs($user)
        ->from(route('project.integrations.edit'))
        ->post(route('project.integrations.telegram-notifier-test'))
        ->assertRedirect(route('project.integrations.edit'))
        ->assertSessionHas('success');

    expect(session('success'))->toBe(__('Test Telegram message sent.'));
});

test('deprecated telegram notifier test alias still works', function () {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $repository = app(SettingsRepositoryService::class);
    $repository->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'notifier_telegram_bot_token',
        ProjectSettingsService::encryptNotifierTelegramBotToken('123456:ABC'),
    );
    $repository->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'notifier_telegram_chat_id',
        '-100123',
    );

    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => true], 200),
    ]);

    $this->actingAs($user)
        ->post(route('project.telegram-notifier-test'))
        ->assertRedirect(route('project.integrations.edit'))
        ->assertSessionHas('success');
});

test('registration is blocked when disabled in project settings', function () {
    $this->skipUnlessFortifyFeature(Features::registration());

    $admin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($admin)
        ->put(route('project.security.update'), baseSecurityPayload([
            'registration_enabled' => false,
        ]))
        ->assertSessionHasNoErrors();

    auth()->logout();

    $this->get(route('register'))->assertForbidden();

    $this->post(route('register.store'), [
        'first_name' => 'Blocked',
        'last_name' => 'User',
        'email' => 'blocked@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasErrors('email');

    $this->assertGuest();
    expect(User::query()->where('email', 'blocked@example.com')->exists())->toBeFalse();
});
