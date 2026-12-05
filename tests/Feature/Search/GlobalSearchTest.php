<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('guests cannot search', function (): void {
    $this->getJson(route('search', ['query' => 'ab']))
        ->assertUnauthorized();
});

test('search requires at least two characters', function (): void {
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($user)
        ->getJson(route('search', ['query' => 'a']))
        ->assertUnprocessable();
});

test('search returns users the viewer may list and omits groups without viewAny', function (): void {
    $this->seed(RoleSeeder::class);

    $admin = User::factory()->create([
        'first_name' => 'Zelda',
        'last_name' => 'Search',
        'email' => 'zelda.search@example.test',
    ]);
    $admin->assignRole(RoleEnum::Admin->value);

    $limited = User::factory()->create();
    $role = Role::query()->create([
        'name' => 'search-limited-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([
        PermissionEnum::CanShowDashboard->value,
        PermissionEnum::CanShowUsers->value,
    ]);
    $limited->syncRoles([$role]);

    UserGroup::factory()->create(['name' => 'Hidden Group Search']);

    $this->actingAs($limited)
        ->getJson(route('search', ['query' => 'Zelda']))
        ->assertOk()
        ->assertJsonPath('groups.0.type', 'users')
        ->assertJsonFragment(['label' => 'Zelda Search'])
        ->assertJsonMissing(['type' => 'groups']);
});
