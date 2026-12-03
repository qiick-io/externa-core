<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\EffectivePermissionResolverService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

test('effective permission resolver unions direct roles and group roles', function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $resolver = app(EffectivePermissionResolverService::class);

    $directRole = Role::query()->firstOrCreate([
        'name' => 'direct-editor',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $directRole->syncPermissions([PermissionEnum::CanEditUsers->value]);

    $groupRole = Role::query()->firstOrCreate([
        'name' => 'group-viewer',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $groupRole->syncPermissions([PermissionEnum::CanShowCollections->value]);

    $user = User::factory()->create();
    $user->assignRole($directRole);

    $group = UserGroup::query()->create([
        'name' => 'Editors',
    ]);
    $group->roles()->attach($groupRole);
    $user->groups()->attach($group);

    $permissions = $resolver->permissionsFor($user);

    expect($permissions)->toContain(PermissionEnum::CanEditUsers->value)
        ->and($permissions)->toContain(PermissionEnum::CanShowCollections->value);

    expect($resolver->roleNamesFor($user))->toContain('direct-editor', 'group-viewer');
    expect($resolver->effectiveRoleIds($user))->toEqualCanonicalizing([
        (int) $directRole->id,
        (int) $groupRole->id,
    ]);
});

test('super admin resolver exposes all enum permissions and role name', function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);

    $resolver = app(EffectivePermissionResolverService::class);

    expect($resolver->isSuperAdmin($user))->toBeTrue()
        ->and($resolver->permissionsFor($user))->toEqual(PermissionEnum::values())
        ->and($resolver->hasPermission($user, PermissionEnum::CanForceDeleteCollections->value))->toBeTrue()
        ->and($resolver->roleNamesFor($user))->toContain(RoleEnum::SuperAdmin->value);
});

test('soft-deleted group no longer grants its roles permissions and restore brings them back', function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $groupRole = Role::query()->firstOrCreate([
        'name' => 'group-permission-holder',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $groupRole->syncPermissions([PermissionEnum::CanShowUsers->value]);

    $user = User::factory()->create();
    $group = UserGroup::query()->create([
        'name' => 'Soft-delete permission group',
    ]);
    $group->roles()->attach($groupRole);
    $user->groups()->attach($group);

    $resolver = app(EffectivePermissionResolverService::class);

    expect($resolver->hasPermission($user, PermissionEnum::CanShowUsers->value))->toBeTrue();

    $group->delete();
    $resolver->forget($user);

    expect($resolver->hasPermission($user, PermissionEnum::CanShowUsers->value))->toBeFalse()
        ->and($resolver->roleNamesFor($user))->not->toContain('group-permission-holder');

    $group->restore();
    $resolver->forget($user);

    expect($resolver->hasPermission($user, PermissionEnum::CanShowUsers->value))->toBeTrue()
        ->and($resolver->roleNamesFor($user))->toContain('group-permission-holder');
});

test('reader without extra roles only receives show permissions from role', function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $readerRole = Role::query()->firstOrCreate([
        'name' => RoleEnum::Reader->value,
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);

    $readerRole->syncPermissions(
        collect(PermissionEnum::cases())
            ->filter(fn (PermissionEnum $permission): bool => str_starts_with($permission->value, 'can-show-'))
            ->map(fn (PermissionEnum $permission): string => $permission->value)
            ->all(),
    );

    $user = User::factory()->create();
    $user->assignRole($readerRole);

    $resolver = app(EffectivePermissionResolverService::class);

    expect($resolver->hasPermission($user, PermissionEnum::CanShowUsers->value))->toBeTrue()
        ->and($resolver->hasPermission($user, PermissionEnum::CanDeleteUsers->value))->toBeFalse();
});
