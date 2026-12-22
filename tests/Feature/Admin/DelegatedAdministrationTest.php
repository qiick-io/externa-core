<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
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

    $this->actingAs($editor)->postJson(route('groups.store'), [
        'name' => 'Operations',
        'role_ids' => [$role->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('role_ids');
});
