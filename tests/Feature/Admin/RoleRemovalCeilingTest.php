<?php

declare(strict_types=1);

use App\Ai\Tools\ManageRoles;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionSyncService;
use App\Services\Api\FilePermissionSyncService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Laravel\Ai\Tools\Request as ToolRequest;
use Spatie\Permission\Models\Permission;

/*
 * Taking a permission or a resource grant away from a role needs the same authority as giving it.
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->confirmSensitiveRequests();
    $this->editorRole = Role::factory()->create();
    $this->editorRole->givePermissionTo([
        PermissionEnum::CanShowRoles->value, PermissionEnum::CanEditRoles->value, PermissionEnum::CanDeleteRoles->value, PermissionEnum::CanShowUsers->value,
    ]);
    $this->editor = User::factory()->create();
    $this->editor->assignRole($this->editorRole);
    $this->actingAs($this->editor);
});

/** @return list<int> */
function permissionIds(PermissionEnum ...$permissions): array
{
    return Permission::query()->whereIn('name', array_map(fn (PermissionEnum $permission): string => $permission->value, $permissions))->pluck('id')->all();
}

it('refuses to take permissions the editor does not hold from a role', function (): void {
    config()->set('ai.tools.destructive_enabled', true);
    $admin = Role::query()->where('name', RoleEnum::Admin->value)->sole();
    $before = $admin->permissions()->count();

    $this->putJson(route('roles.update', $admin), ['name' => 'admin', 'permission_ids' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('permission_ids');
    expect((string) (new ManageRoles)->handle(new ToolRequest(['action' => 'update', 'role_id' => $admin->id, 'permission_names_json' => '[]'])))
        ->toBe('Error: You can only remove permissions you hold.')
        ->and($admin->permissions()->count())->toBe($before);
});

it('takes a permission the editor holds and leaves the others', function (): void {
    $role = Role::factory()->create();
    $role->givePermissionTo([PermissionEnum::CanShowUsers->value, PermissionEnum::CanManageProjectSettings->value]);

    $this->put(route('roles.update', $role), ['permission_ids' => permissionIds(PermissionEnum::CanManageProjectSettings)])->assertSessionHasNoErrors();

    expect($role->permissions()->pluck('name')->all())->toBe([PermissionEnum::CanManageProjectSettings->value]);
});

it('refuses to delete a role with permissions the editor does not hold', function (): void {
    [$higher, $equal] = Role::factory()->count(2)->create()->all();
    $higher->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);
    $equal->givePermissionTo(PermissionEnum::CanShowUsers->value);

    $this->deleteJson(route('roles.destroy', $higher))->assertForbidden();
    $this->postJson(route('roles.bulk-actions'), ['action' => 'delete', 'ids' => [$equal->id, $higher->id]])->assertForbidden();
    expect(Role::query()->whereKey([$higher->id, $equal->id])->count())->toBe(2);

    $this->delete(route('roles.destroy', $equal))->assertRedirect();
    $this->assertModelMissing($equal);
});

it('refuses to change or drop resource grants the editor does not hold', function (): void {
    $own = Collection::factory()->create();
    $foreign = Collection::factory()->create();
    grantRoleActions($this->editorRole, $own, [CollectionPermissionActionEnum::Read]);
    $role = Role::factory()->create();
    grantRoleActions($role, $own, [CollectionPermissionActionEnum::Read]);
    grantRoleActions($role, $foreign, [CollectionPermissionActionEnum::Read]);
    grantFileActions($role, [FilePermissionActionEnum::Read]);
    $collections = app(CollectionPermissionSyncService::class)->matrixForRole($role);
    $files = app(FilePermissionSyncService::class)->grantsForRole($role);

    $this->putJson(route('roles.update', $role), ['collection_permissions' => []])->assertUnprocessable()->assertJsonValidationErrors('collection_permissions');
    $this->putJson(route('roles.update', $role), ['file_permissions' => ['read' => false]])->assertUnprocessable()->assertJsonValidationErrors('file_permissions');
    expect(app(CollectionPermissionSyncService::class)->matrixForRole($role))->toEqual($collections)
        ->and(app(FilePermissionSyncService::class)->grantsForRole($role))->toBe($files);
});

it('lets a super-admin take everything', function (): void {
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
    $role = Role::factory()->create();
    $role->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);

    $this->actingAs($superAdmin)->put(route('roles.update', $role), ['permission_ids' => []])->assertSessionHasNoErrors();

    expect($role->permissions()->count())->toBe(0);
});
