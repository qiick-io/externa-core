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

it('shows the env-configured Mail empty state for project managers', function (): void {
    $user = grantProjectSettingsPermissions(User::factory()->create(), [
        PermissionEnum::CanManageProjectSettings->value,
    ]);

    $this->actingAs($user)
        ->get(route('mail.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/mail')
            ->has('mailer')
            ->has('fromAddress')
            ->has('fromName'));
});

it('forbids Settings → Mail without project settings permission', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('mail.edit'))
        ->assertForbidden();
});
