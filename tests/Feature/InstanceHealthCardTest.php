<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\InstanceHealthService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->withoutVite();
});

it('sends the instance health snapshot to an admin and withholds it from a reader', function (): void {
    InstanceHealthService::recordSchedulerHeartbeat();

    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::Admin->value);

    $this->actingAs($admin)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('instanceHealth')
            ->has('instanceHealth.queue.pending')
            ->where('instanceHealth.scheduler.isReadable', true)
            ->where('instanceHealth.excubiaUrl', null));

    $readerRole = Role::query()->firstOrCreate([
        'name' => 'test-dashboard-reader',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $readerRole->syncPermissions([PermissionEnum::CanShowDashboard->value]);

    $reader = User::factory()->create();
    $reader->syncRoles([$readerRole]);

    $this->actingAs($reader)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('instanceHealth')
            ->has('health'));
});

it('marks a missing scheduler heartbeat as never ran, not unreadable', function (): void {
    Cache::forget(InstanceHealthService::SCHEDULER_CACHE_KEY);
    Cache::forget(InstanceHealthService::CACHE_KEY);

    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::Admin->value);

    $this->actingAs($admin)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instanceHealth.scheduler.lastRunAt', null)
            ->where('instanceHealth.scheduler.isReadable', true));
});
