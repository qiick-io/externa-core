<?php

declare(strict_types=1);

use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Released installs keep stored project `name` values; the upgrade migration copies
 * them to fleet `app_name` without dropping the legacy key.
 */
test('app_name migration copies legacy name values and leaves name intact', function (): void {
    $now = now();

    $attributes = [
        'scope' => 'project',
        'group' => 'project',
        'key' => 'name',
        'value' => json_encode('Surviving HQ'),
        'created_at' => $now,
        'updated_at' => $now,
        'scope_id' => null,
    ];

    if (Schema::hasColumn('settings', 'scope_ref')) {
        $attributes['scope_ref'] = '';
    }

    DB::table('settings')->insert($attributes);

    $migration = require database_path('migrations/2026_12_05_212456_migrate_project_settings_name_to_app_name.php');
    $migration->up();

    $repository = app(SettingsRepositoryService::class);

    expect($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'name'))
        ->toBe('Surviving HQ')
        ->and($repository->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'app_name'))
        ->toBe('Surviving HQ')
        ->and(app(ProjectSettingsService::class)->general()->projectName())
        ->toBe('Surviving HQ');
});
