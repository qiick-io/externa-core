<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Notifications\AccountRecoveredNotification;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

/*
 * An administrator changes their own password in the account settings, which ask for the current one.
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->admin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($this->admin);
    $this->confirmSensitiveRequests();
});

it('refuses a new password for the own account in user administration', function (): void {
    $this->put(route('users.update', $this->admin), [
        'first_name' => $this->admin->first_name,
        'email' => $this->admin->email,
        'password' => 'a-brand-new-long-password-1',
    ])->assertSessionHasErrors('password');

    expect(Hash::check('password', $this->admin->fresh()->password))->toBeTrue();
});

it('still saves the own account without a password and sets passwords of others', function (): void {
    Notification::fake();
    $other = User::factory()->create();
    $key = ApiKey::factory()->create(['owner_id' => $other->id]);
    $actorKey = ApiKey::factory()->create(['owner_id' => $this->admin->id]);

    $this->put(route('users.update', $this->admin), [
        'first_name' => 'Renamed',
        'email' => $this->admin->email,
        'password' => '',
    ])->assertSessionHasNoErrors();
    $this->put(route('users.update', $other), [
        'first_name' => $other->first_name,
        'email' => $other->email,
        'password' => 'a-brand-new-long-password-3',
    ])->assertSessionHasNoErrors();

    expect($this->admin->fresh()->first_name)->toBe('Renamed')
        ->and(Hash::check('a-brand-new-long-password-3', $other->fresh()->password))->toBeTrue()
        ->and($key->fresh()->revoked_at)->not->toBeNull()
        ->and($key->fresh()->revoked_by)->toBe($this->admin->id)
        ->and($actorKey->fresh()->revoked_at)->toBeNull();
    $this->assertDatabaseHas('activity_log', ['event' => 'account_recovered', 'subject_id' => $other->id, 'causer_id' => $this->admin->id]);
    Notification::assertSentOnDemand(AccountRecoveredNotification::class, fn ($notification, $channels, $recipient) => $recipient->routes['mail'] === $other->email);
});
