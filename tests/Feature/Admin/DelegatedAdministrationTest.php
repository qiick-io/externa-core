<?php

declare(strict_types=1);

use App\Ai\Tools\ManageRoles;
use App\Ai\Tools\ManageUsers;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Middleware\GuardDelegatedAccessMiddleware;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\DelegatedAccessMutationService;
use App\Services\Authorization\EffectivePermissionResolverService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Tools\Request as ToolRequest;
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

it('keeps new permissions within the delegated collection ceiling when the matrix is omitted', function (bool $usesTool): void {
    config(['ai.tools.write_enabled' => true, 'ai.tools.destructive_enabled' => true, 'ai.tools.write_allow' => ['ManageRoles']]);
    $editor = User::factory()->create();
    $editor->givePermissionTo([
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowCollections->value,
        PermissionEnum::CanEditRoles->value,
    ]);
    $scope = Role::factory()->create();
    $editor->assignRole($scope);
    grantRoleActions($scope, Collection::factory()->create(), [CollectionPermissionActionEnum::Read]);

    $role = Role::factory()->create();
    User::factory()->create()->assignRole($role);
    $this->actingAs($editor);
    if ($usesTool) {
        expect((string) (new ManageRoles)->handle(new ToolRequest([
            'action' => 'update',
            'role_id' => $role->id,
            'permission_names_json' => [PermissionEnum::CanShowCollections->value],
        ])))->toContain('You can only grant resource access you hold.');
    } else {
        $permission = Permission::findByName(PermissionEnum::CanShowCollections->value);
        $this->putJson(route('roles.update', $role), ['permission_ids' => [$permission->id]])
            ->assertUnprocessable();
    }

    expect($role->refresh()->permissions()->exists())->toBeFalse();
})->with([false, true]);

it('preserves the account ceiling when delegated role or group changes remove its last collection grant', function (string $surface): void {
    config(['ai.tools.write_enabled' => true, 'ai.tools.destructive_enabled' => true, 'ai.tools.write_allow' => ['ManageRoles', 'ManageUsers']]);
    $editor = User::factory()->create();
    $editor->givePermissionTo([
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanEditUsers->value,
        PermissionEnum::CanDeleteRoles->value,
        PermissionEnum::CanDeleteGroups->value,
        PermissionEnum::CanForceDeleteCollections->value,
    ]);
    $siteReader = Role::factory()->create();
    $siteReader->givePermissionTo(PermissionEnum::CanShowCollections->value);
    $scope = Role::factory()->create();
    $collection = Collection::factory()->create();
    grantRoleActions($scope, $collection, [CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Delete]);

    $editor->assignRole($siteReader);
    $group = UserGroup::factory()->create();
    if (in_array($surface, ['group membership', 'group deletion'], true)) {
        $group->roles()->attach($scope);
        $group->users()->attach($editor);
    } else {
        $editor->assignRole($scope);
    }

    if ($surface === 'collection deletion') {
        $collection->delete();
    }

    $this->actingAs($editor);
    match ($surface) {
        'membership' => $this->putJson(route('users.update', $editor), ['role_ids' => [$siteReader->id]])->assertUnprocessable(),
        'group membership' => $this->putJson(route('users.update', $editor), ['group_ids' => []])->assertUnprocessable(),
        'group deletion' => $this->deleteJson(route('groups.destroy', $group))->assertUnprocessable(),
        'collection deletion' => $this->deleteJson(route('collections.force-delete', $collection))->assertUnprocessable(),
        'role deletion' => $this->deleteJson(route('roles.destroy', $scope))->assertUnprocessable(),
        'tool membership' => expect((string) (new ManageUsers)->handle(new ToolRequest([
            'action' => 'update', 'user_id' => $editor->id, 'role_names_json' => [$siteReader->name],
        ])))->toContain('You can only grant resource access you hold.'),
        'tool role deletion' => expect((string) (new ManageRoles)->handle(new ToolRequest([
            'action' => 'delete', 'role_id' => $scope->id,
        ])))->toContain('You can only grant resource access you hold.'),
    };

    $this->assertModelExists($scope);
    $this->assertModelExists($collection);
    expect(app(EffectivePermissionResolverService::class)->effectiveRoleIds($editor->refresh()))
        ->toContain($scope->id);
})->with(['membership', 'group membership', 'group deletion', 'collection deletion', 'role deletion', 'tool membership', 'tool role deletion']);

it('keeps an existing GraphQL key within the account ceiling after a rejected role change', function (): void {
    $this->seed(RoleSeeder::class);
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditUsers->value);
    $reader = Role::findByName(RoleEnum::Reader->value);
    $limit = Role::factory()->create();
    $editor->assignRole($reader, $limit);
    $visibleCollection = Collection::factory()->create(['slug' => 'visible-content']);
    $otherCollection = Collection::factory()->create(['slug' => 'other-content']);
    $visibleItem = CollectionItem::factory()->for($visibleCollection)->create();
    $otherItem = CollectionItem::factory()->for($otherCollection)->create();
    grantRoleActions($limit, $visibleCollection, [CollectionPermissionActionEnum::Read]);

    $credential = makeApiKeyForRole();
    grantRoleActions($credential['role'], $visibleCollection, [CollectionPermissionActionEnum::Read]);
    grantRoleActions($credential['role'], $otherCollection, [CollectionPermissionActionEnum::Read]);
    $credential['key']->forceFill(['owner_id' => $editor->id])->save();

    $this->actingAs($editor)->putJson(route('users.update', $editor), [
        'role_ids' => [$reader->id],
    ])->assertUnprocessable();

    $this->withToken($credential['plain'])->postJson('/api/graphql', [
        'query' => 'query { visible: item(collection: "visible-content", id: "'.$visibleItem->id.'") { id } other: item(collection: "other-content", id: "'.$otherItem->id.'") { id } }',
    ])->assertOk()->assertJsonPath('data.visible.id', (string) $visibleItem->id)
        ->assertJsonPath('data.other', null)
        ->assertJsonStructure(['errors']);
});

it('checks collection access that a permission change would activate on an existing role', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo([PermissionEnum::CanShowCollections->value, PermissionEnum::CanEditRoles->value]);
    $editorRole = Role::factory()->create();
    $editor->assignRole($editorRole);
    grantRoleActions($editorRole, Collection::factory()->create(), [CollectionPermissionActionEnum::Read]);

    $memberRole = Role::factory()->create();
    User::factory()->create()->assignRole($memberRole);
    grantRoleActions($memberRole, Collection::factory()->create(), [CollectionPermissionActionEnum::Read]);
    $permission = Permission::findByName(PermissionEnum::CanShowCollections->value);

    $this->actingAs($editor)->putJson(route('roles.update', $memberRole), ['permission_ids' => [$permission->id]])
        ->assertUnprocessable();
    expect($memberRole->refresh()->permissions()->exists())->toBeFalse();
});

it('keeps a deactivated or deleted super-admin out of reach of a delegated administrator', function (string $state): void {
    $this->seed(RoleSeeder::class);
    $editor = User::factory()->create();
    $editor->givePermissionTo([PermissionEnum::CanEditUsers->value, PermissionEnum::CanRestoreUsers->value]);
    $target = User::factory()->create(['is_active' => $state !== 'deactivated']);
    $target->assignRole(RoleEnum::SuperAdmin->value);
    if ($state === 'deleted') {
        $target->delete();
    }

    expect($editor->can('update', $target))->toBeFalse()
        ->and($editor->can('updateCredentials', $target))->toBeFalse()
        ->and($editor->can('restore', $target))->toBeFalse();
})->with(['deactivated', 'deleted']);

it('restricts credential changes on a deactivated account by the access it regains', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditUsers->value);
    $member = User::factory()->create(['is_active' => false]);
    $member->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);

    $this->actingAs($editor)->putJson(route('users.update', $member), [
        'email' => 'changed@example.test',
    ])->assertForbidden();
});

it('compares the assigned access of a deactivated account across a delegated change', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditUsers->value);
    $member = User::factory()->create(['is_active' => false]);
    $member->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);
    $mutations = app(DelegatedAccessMutationService::class);

    // Reactivation restores what the account already held, so it is no gain.
    $mutations->execute($editor, fn (): array => [$member->id], fn () => $member->update(['is_active' => true]));
    expect($member->refresh()->is_active)->toBeTrue();

    $member->update(['is_active' => false]);
    expect(fn () => $mutations->execute($editor, fn (): array => [$member->id], fn () => $member->givePermissionTo(PermissionEnum::CanManageApiKeys->value)))
        ->toThrow(ValidationException::class)
        ->and(app(EffectivePermissionResolverService::class)->permissionsFor($member->refresh()))->toBe([]);
});

it('checks a previously affected account past the first batch after it leaves the query', function (): void {
    $editor = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditUsers->value);
    $members = User::factory()->count(101)->create(['is_active' => false]);
    $target = $members->last();
    $mutations = app(DelegatedAccessMutationService::class);

    expect(fn () => $mutations->execute(
        $editor,
        fn () => User::query()->whereKey($members->modelKeys())->where('is_active', false),
        function () use ($target): void {
            $target->update(['is_active' => true]);
            $target->givePermissionTo(PermissionEnum::CanManageApiKeys->value);
        },
    ))->toThrow(ValidationException::class);

    expect($target->refresh()->is_active)->toBeFalse()
        ->and($target->hasDirectPermission(PermissionEnum::CanManageApiKeys->value))->toBeFalse();
});

it('restores a deleted account only within the access its administrator holds', function (string $surface, bool $isWithinCeiling, bool $hasArchivedGroup): void {
    config(['ai.tools.write_enabled' => true, 'ai.tools.destructive_enabled' => true, 'ai.tools.write_allow' => ['ManageUsers']]);
    $administrator = User::factory()->create();
    $administrator->givePermissionTo([
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanRestoreUsers->value,
        PermissionEnum::CanShowUsers->value,
    ]);
    $role = Role::factory()->create();
    $role->givePermissionTo($isWithinCeiling ? PermissionEnum::CanShowUsers->value : PermissionEnum::CanManageProjectSettings->value);
    $allowedMember = $surface === 'bulk' ? User::factory()->create() : null;
    $allowedMember?->delete();
    $member = User::factory()->create();
    if ($hasArchivedGroup) {
        $group = UserGroup::factory()->create();
        $group->roles()->attach($role);
        $group->users()->attach($member);
        $group->delete();
    } else {
        $member->assignRole($role);
    }
    $member->delete();
    $this->actingAs($administrator);

    if ($surface === 'ai') {
        $result = (string) (new ManageUsers)->handle(new ToolRequest(['action' => 'restore', 'user_id' => $member->id]));
        expect($result)->toContain($isWithinCeiling ? '"ok": true' : 'You can only restore an account whose access you hold.');
    } else {
        $response = $allowedMember === null
            ? $this->postJson(route('users.restore', $member))
            : $this->postJson(route('users.bulk-actions'), ['action' => 'restore', 'ids' => [$allowedMember->id, $member->id]]);
        $isWithinCeiling ? $response->assertRedirect() : $response->assertForbidden();
    }

    expect($member->refresh()->trashed())->toBe(! $isWithinCeiling);
    if ($allowedMember !== null) {
        expect($allowedMember->refresh()->trashed())->toBe(! $isWithinCeiling);
    }
})->with(['single', 'bulk', 'ai'])
    ->with(['above the ceiling' => false, 'within the ceiling' => true])
    ->with(['direct role' => false, 'archived group role' => true]);

it('accounts for archived group resource grants when a delegated administrator changes a user email', function (bool $isWithinCeiling): void {
    $editor = grantCollectionPermissions(User::factory()->create());
    $member = User::factory()->create();
    $editor->givePermissionTo(PermissionEnum::CanEditUsers->value);
    $editorRole = Role::factory()->create();
    $memberRole = Role::factory()->create();
    $memberRole->givePermissionTo(PermissionEnum::CanShowCollections->value);
    $editor->assignRole($editorRole);
    $collection = Collection::factory()->create();
    grantRoleActions($editorRole, $collection, [CollectionPermissionActionEnum::Read]);
    grantRoleActions($memberRole, $isWithinCeiling ? $collection : Collection::factory()->create(), [CollectionPermissionActionEnum::Read]);

    $group = UserGroup::factory()->create();
    $group->roles()->attach($memberRole);
    $group->users()->attach($member);
    $group->delete();
    $originalEmail = $member->email;
    $newEmail = 'updated-member@example.test';

    $response = $this->actingAs($editor)->putJson(route('users.update', $member), ['email' => $newEmail]);
    if ($isWithinCeiling) {
        $response->assertRedirect();
    } else {
        $response->assertForbidden();
    }

    expect($member->refresh()->email)->toBe($isWithinCeiling ? $newEmail : $originalEmail);
})->with(['above the ceiling' => false, 'within the ceiling' => true]);

it('uses the delegated access guard for single user restores', function (): void {
    expect(Route::getRoutes()->getByName('users.restore')?->gatherMiddleware())
        ->toContain(GuardDelegatedAccessMiddleware::class);
});
