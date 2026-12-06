<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('general settings accept app_name and dual-write legacy name', function (): void {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.update'), baseProjectPayload([
            'app_name' => 'Fleet Name',
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.edit'));

    $repository = app(SettingsRepositoryService::class);

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'app_name'))
        ->toBe('Fleet Name')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'name'))
        ->toBe('Fleet Name')
        ->and(app(ProjectSettingsService::class)->general()->projectName())
        ->toBe('Fleet Name');
});

test('general settings still accept legacy name payload key', function (): void {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->put(route('project.update'), [
            'name' => 'Legacy Client Name',
            'description' => null,
            'url' => null,
            'report_issue_url' => null,
            'report_bug_url' => null,
            'report_error_url' => null,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('project.edit'));

    $repository = app(SettingsRepositoryService::class);

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'app_name'))
        ->toBe('Legacy Client Name')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'name'))
        ->toBe('Legacy Client Name');
});

test('general settings migrate legacy stored name into app_name on read', function (): void {
    $repository = app(SettingsRepositoryService::class);
    $repository->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'name', 'Stored Legacy');

    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->get(route('project.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/project')
            ->where('project.app_name', 'Stored Legacy')
            ->where('project.name', 'Stored Legacy'));
});

test('activity retention days stays absent on externa general', function (): void {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->get(route('project.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/project')
            ->missing('project.activity_retention_days'));
});
