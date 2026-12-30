<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

it('shows install readiness on Settings → System for project managers', function (): void {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->get(route('system.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/system')
            ->where('status', 'ok')
            ->has('checks.database')
            ->has('queueConnection')
            ->has('sessionDriver')
            ->has('cacheStore'));
});

it('forbids Settings → System without project settings permission', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('system.index'))
        ->assertForbidden();
});
