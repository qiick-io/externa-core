<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->withoutVite();
});

it('bridges session flash into Inertia flash for each identical delivery (FB1)', function (): void {
    $role = Role::query()->firstOrCreate([
        'name' => 'test-flash-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanShowDashboard->value]);

    $user = User::factory()->create();
    $user->syncRoles([$role]);

    $this->actingAs($user)
        ->withSession(['success' => 'Saved'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->hasFlash('success', 'Saved'));

    $this->actingAs($user)
        ->withSession(['success' => 'Saved'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->hasFlash('success', 'Saved'));
});

it('omits Inertia flash when there is no session flash', function (): void {
    $role = Role::query()->firstOrCreate([
        'name' => 'test-flash-empty-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanShowDashboard->value]);

    $user = User::factory()->create();
    $user->syncRoles([$role]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->missingFlash('success')
            ->missingFlash('error')
            ->missingFlash('warning'));
});
