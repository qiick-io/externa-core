<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/*
 * An operator restores access for a person who lost every second factor, after verifying who they are.
 */

beforeEach(function (): void {
    $this->user = User::factory()->withTwoFactor()->create(['remember_token' => 'previous-token']);
    $this->user->passkeys()->create([
        'name' => 'Lost phone',
        'credential_id' => 'cred-lost-'.uniqid(),
        'credential' => ['publicKeyCredentialId' => 'cred-lost', 'aaguid' => '00000000-0000-0000-0000-000000000000'],
    ]);
});

it('removes the second factors, signs the account out everywhere and records who did it', function (): void {
    config(['session.driver' => 'database']);
    DB::table('sessions')->insert(['id' => 'lost-device', 'user_id' => $this->user->id, 'payload' => '', 'last_activity' => now()->unix()]);

    // The record is kept even where the activity log is switched off.
    config(['activitylog.enabled' => false]);

    $this->artisan('externa:reset-factors', [
        'email' => $this->user->email, '--reason' => 'Identity checked by video call', '--operator' => 'Ticket 123, on-call admin', '--force' => true,
    ])->assertSuccessful();

    $user = $this->user->fresh();
    expect($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull()
        ->and($user->passkeys()->exists())->toBeFalse()
        ->and($user->remember_token)->not->toBe('previous-token')
        // A password someone else may know would sign in again without the factors.
        ->and($user->password)->toBeNull();
    $this->assertDatabaseMissing('sessions', ['id' => 'lost-device']);
    $entry = Activity::query()->where('event', 'second_factors_reset')->sole();
    expect($entry->subject_id)->toBe($user->id)
        ->and(data_get($entry->properties, 'reason'))->toBe('Identity checked by video call')
        ->and(data_get($entry->properties, 'operator'))->toBe('Ticket 123, on-call admin')
        ->and(data_get($entry->properties, 'os_user'))->toBe(get_current_user());
});

it('changes nothing in a dry run or without a reason or operator', function (array $options): void {
    $this->artisan('externa:reset-factors', ['email' => $this->user->email, '--force' => true, ...$options]);

    expect($this->user->fresh()->two_factor_secret)->not->toBeNull()
        ->and($this->user->passkeys()->exists())->toBeTrue()
        ->and(Activity::query()->where('event', 'second_factors_reset')->exists())->toBeFalse();
})->with([
    'dry run' => [['--reason' => 'Checked', '--operator' => 'Admin', '--dry-run' => true]],
    'no reason' => [['--operator' => 'Admin']],
    'no operator' => [['--reason' => 'Checked']],
]);
