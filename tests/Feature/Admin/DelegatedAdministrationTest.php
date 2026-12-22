<?php

declare(strict_types=1);

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->confirmSensitiveRequests();
});

it('validates whether a delegated user editor can grant a submitted role', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditUsers->value);
    $member = User::factory()->create();
    $role = Role::factory()->create();
    $role->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);

    $this->actingAs($editor)->putJson(route('users.update', $member), [
        'role_ids' => [$role->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('role_ids');
});

it('restricts credential changes to accounts within the editors permission ceiling', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditUsers->value);
    $member = User::factory()->create();
    $member->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);

    $this->actingAs($editor)->putJson(route('users.update', $member), [
        'email' => 'changed@example.test',
    ])->assertForbidden();
});

it('validates whether a delegated role editor can grant a submitted permission', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditRoles->value);
    $role = Role::factory()->create();
    $permission = Permission::findByName(PermissionEnum::CanShowUsers->value);

    $this->actingAs($editor)->putJson(route('roles.update', $role), [
        'permission_ids' => [$permission->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('permission_ids');
});

it('validates whether a delegated group creator can grant a submitted role', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanCreateGroups->value);
    $role = Role::factory()->create();
    $role->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);

    $this->actingAs($editor)->postJson(route('groups.store'), [
        'name' => 'Operations',
        'role_ids' => [$role->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('role_ids');
});

it('allows a seeded administrator to assign a role with lesser permissions', function (): void {
    $this->seed(RoleSeeder::class);
    $administrator = User::factory()->create();
    $administrator->assignRole(RoleEnum::Admin->value);
    $member = User::factory()->create();
    $reader = Role::findByName(RoleEnum::Reader->value);

    $this->actingAs($administrator)->putJson(route('users.update', $member), [
        'role_ids' => [$reader->id],
    ])->assertRedirect();

    expect($member->refresh()->hasRole($reader))->toBeTrue();
});

it('preserves the identity of built-in permission records', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo([PermissionEnum::CanEditPermissions->value, PermissionEnum::CanDeletePermissions->value]);
    $permission = Permission::findByName(PermissionEnum::CanEditUsers->value);

    $this->actingAs($editor)->putJson(route('permissions.update', $permission), [
        'name' => 'custom-workflow',
    ])->assertForbidden();
    $this->deleteJson(route('permissions.destroy', $permission))->assertForbidden();

    expect($permission->refresh()->name)->toBe(PermissionEnum::CanEditUsers->value);
});

it('restricts a credential change when the target has broader collection access', function (): void {
    $editor = grantCollectionPermissions(User::factory()->create());
    $member = grantCollectionPermissions(User::factory()->create());
    $editor->givePermissionTo(PermissionEnum::CanEditUsers->value);
    $editorRole = Role::factory()->create();
    $memberRole = Role::factory()->create();
    $editor->assignRole($editorRole);
    $member->assignRole($memberRole);
    grantRoleActions($editorRole, Collection::factory()->create(), [CollectionPermissionActionEnum::Read]);
    grantRoleActions($memberRole, Collection::factory()->create(), [CollectionPermissionActionEnum::Read]);

    $this->actingAs($editor)->putJson(route('users.update', $member), [
        'email' => 'changed@example.test',
    ])->assertForbidden();
});
