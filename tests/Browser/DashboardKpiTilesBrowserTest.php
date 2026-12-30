<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Pest\Browser\Support\Selector;

/**
 * The dashboard's key numbers are KPI tiles (app-ui docs/charts.md, key numbers row): a
 * linked tile is one link named by its label and value. The link has no box of its own
 * (a stretched ::after covers the tile), so it is asserted present, not visible.
 */
function dashboardKpiTileLink(string $name): string
{
    return Selector::getByRoleSelector('link', ['name' => $name, 'exact' => true]);
}

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

it('opens the file manager from the Files tile and the job monitor from Pending jobs', function (): void {
    // The job monitor lists the database queue, so Pending jobs links only on that connection.
    config(['queue.default' => 'database']);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    visit('/dashboard')
        ->assertPresent(dashboardKpiTileLink('Files 0'))
        ->assertMissing(dashboardKpiTileLink('Stale uploads 0'))
        ->keys(dashboardKpiTileLink('Files 0'), 'Enter')
        ->assertPathIs('/files')
        ->assertNoJavaScriptErrors();

    visit('/dashboard/health')
        ->assertSee('Services')
        ->assertSee('database')
        ->keys(dashboardKpiTileLink('Pending jobs 0'), 'Enter')
        ->assertPathIs('/settings/jobs')
        ->assertNoJavaScriptErrors();
});

it('leaves the tiles unlinked for a viewer who cannot open files or jobs', function (): void {
    $role = Role::query()->create([
        'name' => 'dashboard-only-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanShowDashboard->value]);
    $user = User::factory()->create();
    $user->syncRoles([$role]);
    $this->actingAs($user);

    visit('/dashboard')
        ->assertSee('Files')
        ->assertMissing(dashboardKpiTileLink('Files 0'))
        ->assertNoJavaScriptErrors();

    visit('/dashboard/health')
        ->assertSee('Pending jobs')
        ->assertMissing(dashboardKpiTileLink('Pending jobs 0'))
        ->assertNoJavaScriptErrors();
});
