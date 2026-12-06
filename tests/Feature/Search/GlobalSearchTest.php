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

test('search never returns a role the roles index hides (super-admin, null organisation)', function (): void {
    $this->seed(RoleSeeder::class);

    $role = Role::query()->create([
        'name' => 'search-roles-'.uniqid(),
        'guard_name' => 'web',
        'is_assignable' => true,
    ]);
    $role->syncPermissions([
        PermissionEnum::CanShowDashboard->value,
        PermissionEnum::CanShowRoles->value,
    ]);
    $manager = User::factory()->create()->assignRole($role);

    $indexNames = collect($this->actingAs($manager)->getJson(route('roles.index', ['search' => 'super']))->json('data'))
        ->pluck('name');
    expect($indexNames)->not->toContain(RoleEnum::SuperAdmin->value);

    $searchLabels = collect($this->actingAs($manager)->getJson(route('search', ['query' => 'super']))->json('groups'))
        ->flatMap(fn (array $group) => collect($group['items'])->pluck('label'));

    expect($searchLabels)->not->toContain(RoleEnum::SuperAdmin->value);
});

test('a role search hit links to a page a CanShowRoles-only user can open', function (): void {
    $this->seed(RoleSeeder::class);

    $role = Role::query()->create([
        'name' => 'search-roles-view-'.uniqid(),
        'guard_name' => 'web',
        'is_assignable' => true,
    ]);
    $role->syncPermissions([
        PermissionEnum::CanShowDashboard->value,
        PermissionEnum::CanShowRoles->value,
    ]);
    $manager = User::factory()->create()->assignRole($role);
    Role::query()->create([
        'name' => 'probe-visible-role',
        'guard_name' => 'web',
        'is_assignable' => true,
    ]);

    $url = collect($this->actingAs($manager)->getJson(route('search', ['query' => 'probe-visible']))->json('groups'))
        ->firstWhere('type', 'roles')['items'][0]['url'];

    $this->actingAs($manager)->get($url)->assertOk();
});
