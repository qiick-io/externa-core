<?php

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

test('permission sync creates database rows for every enum case', function () {
    Artisan::call('externa:sync-permissions');

    expect(Permission::query()->count())->toBe(count(PermissionEnum::cases()));

    foreach (PermissionEnum::values() as $permissionName) {
        expect(Permission::query()->where('name', $permissionName)->exists())->toBeTrue();
    }
});

test('permission sync with prune removes stale permissions', function () {
    Artisan::call('externa:sync-permissions');

    Permission::query()->create([
        'name' => 'can-obsolete-module',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);

    Artisan::call('externa:sync-permissions', ['--prune' => true]);

    expect(Permission::query()->where('name', 'can-obsolete-module')->exists())->toBeFalse();
});

test('fresh install grants deploy.trigger, ai.prompts.manage and ai.draft to the admin role', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $admin = Role::findByName(RoleEnum::Admin->value);

    expect($admin->hasPermissionTo(PermissionEnum::DeployTrigger->value))->toBeTrue()
        ->and($admin->hasPermissionTo(PermissionEnum::CanManageAiPrompts->value))->toBeTrue()
        ->and($admin->hasPermissionTo(PermissionEnum::CanUseAiItemDrafts->value))->toBeTrue()
        ->and(Role::findByName(RoleEnum::Reader->value)->hasPermissionTo(PermissionEnum::CanUseAiItemDrafts->value))->toBeFalse();
});

test('externa:upgrade grants permissions new since 1.3.0 to admin without restoring revoked ones', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    // 1.3.0 shape: the new permissions do not exist yet, and the operator removed one from admin.
    Permission::query()
        ->whereIn('name', [PermissionEnum::DeployTrigger->value, PermissionEnum::CanManageAiPrompts->value])
        ->delete();
    Role::findByName(RoleEnum::Admin->value)->revokePermissionTo(PermissionEnum::CanManageApiKeys->value);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    useDatabaseCacheStore();
    $this->artisan('externa:upgrade', ['--force' => true, '--no-migrate' => true])->assertSuccessful();

    $admin = Role::findByName(RoleEnum::Admin->value);

    expect($admin->hasPermissionTo(PermissionEnum::DeployTrigger->value))->toBeTrue()
        ->and($admin->hasPermissionTo(PermissionEnum::CanManageAiPrompts->value))->toBeTrue()
        ->and($admin->hasPermissionTo(PermissionEnum::CanManageApiKeys->value))->toBeFalse()
        ->and(Role::findByName(RoleEnum::Reader->value)->hasPermissionTo(PermissionEnum::DeployTrigger->value))->toBeFalse();
});

test('permission sync grants nothing to a role that a person created with the name of the admin role', function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->artisan('externa:sync-permissions')->doesntExpectOutputToContain('was created by a person')->assertSuccessful();
    Role::findByName(RoleEnum::Admin->value)->forceFill(['name' => 'renamed'])->save();

    $this->actingAs(User::factory()->create());
    $taken = Role::query()->create(['name' => RoleEnum::Admin->value, 'guard_name' => 'web']);
    auth()->logout();
    Permission::query()->where('name', PermissionEnum::DeployTrigger->value)->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->artisan('externa:sync-permissions')->expectsOutputToContain("(ID {$taken->id}) was created by a person")->assertSuccessful();
    expect($taken->permissions()->count())->toBe(0);

    // The repair the warning describes.
    $taken->delete();
    $this->seed(RoleSeeder::class);

    $this->artisan('externa:sync-permissions')->doesntExpectOutputToContain('was created by a person')->assertSuccessful();
    expect(Role::findByName(RoleEnum::Admin->value)->hasPermissionTo(PermissionEnum::DeployTrigger->value))->toBeTrue();
});
