<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('authenticated 403 renders the unified error page', function (): void {
    $user = User::factory()->create();
    $role = Role::query()->create([
        'name' => 'err-403-'.uniqid(),
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanShowDashboard->value]);
    $user->syncRoles([$role]);

    Route::middleware(['web', 'auth'])->get('/__test/forbidden', function (): never {
        abort(403);
    });

    $this->actingAs($user)
        ->get('/__test/forbidden')
        ->assertForbidden()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('status', 403)
            ->where('isSignedIn', true));
});

test('authenticated 503 renders the unified error page', function (): void {
    $this->seed(RoleSeeder::class);
    $user = User::factory()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);

    Route::middleware(['web', 'auth'])->get('/__test/unavailable', function (): never {
        abort(503);
    });

    $this->actingAs($user)
        ->get('/__test/unavailable')
        ->assertStatus(503)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('status', 503));
});
