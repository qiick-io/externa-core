<?php

use App\Ai\Agents\AppAssistant;
use App\Ai\Tools\ManageGroups;
use App\Ai\Tools\ManageRoles;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Role as AppRole;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Laravel\Ai\Tools\Request;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    // These tests exercise destructive and security actions, off by default since #766.
    config(['ai.tools.destructive_enabled' => true]);

    config([
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => [
            'ManageCollections',
            'ManageCollectionItems',
            'ImportCollectionCsv',
            'ImportRemoteJson',
            'ManageAiSyncSources',
            'RollbackLastAiTurn',
            'ManageFiles',
            'ManageUsers',
            'ManageRoles',
            'ManageGroups',
            'ExtractPdfText',
        ],
    ]);
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

test('manage roles tool is registered when user can show roles', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowRoles->value,
    ]);

    $tools = collect((new AppAssistant($user))->tools())
        ->map(fn ($tool): string => class_basename($tool))
        ->all();

    expect($tools)->toContain('ManageRoles');
});

test('manage roles duplicates role with permissions', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateRoles->value,
        PermissionEnum::CanShowRoles->value,
    ]);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $source = Role::query()->create([
        'name' => 'source-editor',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $source->givePermissionTo(PermissionEnum::CanShowCollections->value);

    $result = (string) (new ManageRoles)->handle(new Request([
        'action' => 'duplicate',
        'role_id' => $source->id,
        'name' => 'cloned-editor',
    ]));

    expect($result)->toContain('"ok": true')
        ->and($result)->toContain('cloned-editor');

    $clone = Role::query()->where('name', 'cloned-editor')->first();
    expect($clone)->not->toBeNull()
        ->and($clone->hasPermissionTo(PermissionEnum::CanShowCollections->value))->toBeTrue();
});

test('manage roles cannot duplicate super-admin', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateRoles->value,
        PermissionEnum::CanShowRoles->value,
    ]);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $superAdmin = Role::query()->where('name', RoleEnum::SuperAdmin->value)->firstOrFail();

    $result = (string) (new ManageRoles)->handle(new Request([
        'action' => 'duplicate',
        'role_id' => $superAdmin->id,
    ]));

    expect($result)->toContain('cannot be duplicated');
});

test('manage roles creates role with synced permissions', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateRoles->value,
        PermissionEnum::CanShowPermissions->value,
    ]);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $list = (string) (new ManageRoles)->handle(new Request([
        'action' => 'list_permissions',
        'query' => 'collections',
    ]));

    expect($list)->toContain('can-show-collections')
        ->and($list)->not->toContain('Missing permission');

    $result = (string) (new ManageRoles)->handle(new Request([
        'action' => 'create',
        'name' => 'product-manager',
        'permission_names_json' => json_encode([
            PermissionEnum::CanShowCollections->value,
            PermissionEnum::CanCreateCollections->value,
            PermissionEnum::CanEditCollections->value,
        ]),
    ]));

    expect($result)->toContain('"ok": true')
        ->and($result)->toContain('product-manager')
        ->and($result)->toContain(PermissionEnum::CanShowCollections->value);

    $role = Role::query()->where('name', 'product-manager')->first();
    expect($role)->not->toBeNull()
        ->and($role->hasPermissionTo(PermissionEnum::CanShowCollections->value))->toBeTrue()
        ->and($role->hasPermissionTo(PermissionEnum::CanCreateCollections->value))->toBeTrue();
});

test('manage roles denies create without permission', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowRoles->value,
    ]);
    $this->actingAs($user);

    $result = (string) (new ManageRoles)->handle(new Request([
        'action' => 'create',
        'name' => 'blocked-role',
    ]));

    expect($result)->toContain('Missing permission')
        ->and(Role::query()->where('name', 'blocked-role')->exists())->toBeFalse();
});

test('manage roles cannot delete or rename super-admin', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanEditRoles->value,
        PermissionEnum::CanDeleteRoles->value,
    ]);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $superAdmin = Role::query()->where('name', RoleEnum::SuperAdmin->value)->firstOrFail();

    $rename = (string) (new ManageRoles)->handle(new Request([
        'action' => 'update',
        'role_id' => $superAdmin->id,
        'name' => 'not-super-admin',
    ]));

    $delete = (string) (new ManageRoles)->handle(new Request([
        'action' => 'delete',
        'role_id' => $superAdmin->id,
    ]));

    expect($rename)->toContain('cannot be renamed')
        ->and($delete)->toContain('cannot be deleted')
        ->and(Role::query()->where('name', RoleEnum::SuperAdmin->value)->exists())->toBeTrue();
});

test('manage roles refuses to delete a role that API keys still use', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanDeleteRoles->value,
    ]);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $role = AppRole::factory()->create(['name' => 'ai-api-bound']);
    ApiKey::factory()->create(['role_id' => $role->id]);

    $result = (string) (new ManageRoles)->handle(new Request([
        'action' => 'delete',
        'role_id' => $role->id,
    ]));

    expect($result)->toBe('Error: This role cannot be deleted while 1 API key(s) still use it.')
        ->and(AppRole::query()->whereKey($role->id)->exists())->toBeTrue();
});

test('manage roles refuses to delete locked system roles, even for a super-admin', function () {
    $roleManager = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanDeleteRoles->value,
    ]);
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
    $systemRole = AppRole::factory()->system()->create(['name' => 'system-role']);
    $publicRole = AppRole::findByName(RoleEnum::Public->value);

    foreach ([$roleManager, $superAdmin] as $actor) {
        $this->actingAs($actor);

        foreach ([$systemRole, $publicRole] as $lockedRole) {
            $result = (string) (new ManageRoles)->handle(new Request([
                'action' => 'delete',
                'role_id' => $lockedRole->id,
            ]));

            expect($result)->toBe($actor->is($superAdmin)
                ? 'Error: This role cannot be deleted.'
                : 'Error: This action requires an instance administrator.');
        }
    }

    expect(AppRole::query()->whereKey([$systemRole->id, $publicRole->id])->count())->toBe(2);
});

test('manage roles refuses to rename locked system roles but still updates their permissions', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanEditRoles->value,
    ]);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);
    $systemRole = AppRole::factory()->system()->create(['name' => 'system-role']);

    $rename = (string) (new ManageRoles)->handle(new Request([
        'action' => 'update',
        'role_id' => $systemRole->id,
        'name' => 'renamed-system-role',
    ]));
    $permissions = (string) (new ManageRoles)->handle(new Request([
        'action' => 'update',
        'role_id' => $systemRole->id,
        'permission_names_json' => json_encode([PermissionEnum::CanShowCollections->value]),
    ]));

    expect($rename)->toBe('Error: System roles cannot be renamed.')
        ->and($permissions)->toContain('"ok": true')
        ->and($systemRole->fresh()->name)->toBe('system-role')
        ->and($systemRole->fresh()->hasPermissionTo(PermissionEnum::CanShowCollections->value))->toBeTrue();
});

test('manage roles updates the super-admin role permissions without renaming it', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanEditRoles->value,
    ]);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);
    $superAdminRole = AppRole::findByName(RoleEnum::SuperAdmin->value);

    $result = (string) (new ManageRoles)->handle(new Request([
        'action' => 'update',
        'role_id' => $superAdminRole->id,
        'permission_names_json' => json_encode([PermissionEnum::CanShowCollections->value]),
    ]));

    expect($result)->toContain('"ok": true')
        ->and($superAdminRole->fresh()->name)->toBe(RoleEnum::SuperAdmin->value);
});

test('manage roles updates permissions and deletes custom role', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateRoles->value,
        PermissionEnum::CanEditRoles->value,
        PermissionEnum::CanDeleteRoles->value,
    ]);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($user);

    $create = json_decode((string) (new ManageRoles)->handle(new Request([
        'action' => 'create',
        'name' => 'temp-editor',
        'permission_names_json' => json_encode([PermissionEnum::CanShowCollections->value]),
    ])), true);

    $roleId = $create['role']['id'];

    $update = (string) (new ManageRoles)->handle(new Request([
        'action' => 'update',
        'role_id' => $roleId,
        'permission_names_json' => json_encode([
            PermissionEnum::CanShowCollections->value,
            PermissionEnum::CanEditCollections->value,
        ]),
    ]));

    expect($update)->toContain('"ok": true')
        ->and($update)->toContain(PermissionEnum::CanEditCollections->value);

    $delete = (string) (new ManageRoles)->handle(new Request([
        'action' => 'delete',
        'role_id' => $roleId,
    ]));

    expect($delete)->toContain('"ok": true')
        ->and(Role::query()->whereKey($roleId)->exists())->toBeFalse();
});

test('manage groups creates group with roles and members', function () {
    $actor = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateGroups->value,
        PermissionEnum::CanShowGroups->value,
    ]);
    $member = User::factory()->create();
    $actor->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($actor);

    $result = (string) (new ManageGroups)->handle(new Request([
        'action' => 'create',
        'name' => 'Catalog team',
        'description' => 'Owns catalog content',
        'role_names_json' => json_encode([RoleEnum::Reader->value]),
        'user_ids_json' => json_encode([$member->id]),
    ]));

    expect($result)->toContain('"ok": true')
        ->and($result)->toContain('Catalog team');

    $group = UserGroup::query()->where('name', 'Catalog team')->first();
    expect($group)->not->toBeNull()
        ->and($group->roles()->pluck('name')->all())->toContain(RoleEnum::Reader->value)
        ->and($group->users()->pluck('users.id')->all())->toContain($member->id);
});

test('manage groups denies create without permission and supports soft delete restore', function () {
    $denied = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowGroups->value,
    ]);
    $this->actingAs($denied);

    $blocked = (string) (new ManageGroups)->handle(new Request([
        'action' => 'create',
        'name' => 'Nope',
    ]));

    expect($blocked)->toContain('Missing permission');

    $actor = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateGroups->value,
        PermissionEnum::CanDeleteGroups->value,
        PermissionEnum::CanRestoreGroups->value,
    ]);
    $actor->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($actor);

    $created = json_decode((string) (new ManageGroups)->handle(new Request([
        'action' => 'create',
        'name' => 'Soft group',
    ])), true);

    $groupId = $created['group']['id'];

    $deleted = (string) (new ManageGroups)->handle(new Request([
        'action' => 'delete',
        'group_id' => $groupId,
    ]));

    expect($deleted)->toContain('"ok": true')
        ->and(UserGroup::query()->find($groupId))->toBeNull()
        ->and(UserGroup::query()->onlyTrashed()->find($groupId))->not->toBeNull();

    $restored = (string) (new ManageGroups)->handle(new Request([
        'action' => 'restore',
        'group_id' => $groupId,
    ]));

    expect($restored)->toContain('"ok": true')
        ->and(UserGroup::query()->find($groupId))->not->toBeNull();
});

test('app assistant registers manage groups for group permissions', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowGroups->value,
    ]);

    $tools = collect((new AppAssistant($user))->tools())
        ->map(fn ($tool): string => class_basename($tool))
        ->all();

    expect($tools)->toContain('ManageGroups')
        ->and($tools)->not->toContain('ManageRoles');
});
