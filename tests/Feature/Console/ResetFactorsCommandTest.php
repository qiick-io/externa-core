<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\AccountRecoveredNotification;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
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
    Notification::fake();
    $key = ApiKey::factory()->create(['owner_id' => $this->user->id]);
    $principals = app(PrincipalDirectoryContract::class);
    $root = $principals->forMember($this->user, Organisation::DEFAULT_ID);
    $service = $principals->createService('service', Organisation::DEFAULT_ID, 'Integration', $root);
    $serviceKey = ApiKey::factory()->create([
        'owner_principal_id' => $service->id, 'created_by' => $this->user->id, 'organisation_id' => Organisation::DEFAULT_ID,
    ]);
    $client = Client::factory()->asPublic()->create();
    $grant = ApiKey::factory()->create(['owner_id' => $this->user->id, 'oauth_client_id' => $client->getKey()]);
    $tokenId = (string) Str::uuid();
    DB::table('oauth_access_tokens')->insert([
        'id' => $tokenId, 'user_id' => $this->user->id, 'client_id' => $client->getKey(), 'revoked' => false,
    ]);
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
        ->and($user->password)->toBeNull()
        ->and($key->fresh()->revoked_at)->not->toBeNull()
        ->and($key->fresh()->revoked_by)->toBeNull()
        ->and($serviceKey->fresh()->revoked_at)->toBeNull()
        ->and($grant->fresh()->revoked_at)->not->toBeNull()
        ->and($grant->fresh()->revoked_by)->toBeNull();
    $this->assertDatabaseHas('oauth_access_tokens', ['id' => $tokenId, 'revoked' => true]);
    $revocation = Activity::query()->where('event', 'api_key_revoked')->where('subject_id', $key->id)->sole();
    expect($revocation->causer_id)->toBeNull()
        ->and($revocation->properties->get('actor_kind'))->toBe('unattended');
    $this->assertDatabaseMissing('sessions', ['id' => 'lost-device']);
    Notification::assertSentOnDemand(AccountRecoveredNotification::class);
    $entry = Activity::query()->where('event', 'second_factors_reset')->sole();
    expect($entry->subject_id)->toBe($user->id)
        ->and(data_get($entry->properties, 'reason'))->toBe('Identity checked by video call')
        ->and(data_get($entry->properties, 'operator'))->toBe('Ticket 123, on-call admin')
        // The process that ran the command, not the owner of the script file.
        ->and(data_get($entry->properties, 'os_user'))->toBe(function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid())['name'] : 'unavailable');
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

it('keeps the last administrator who can sign in without SSO while SSO-only sign-in is on', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'oidc_enabled' => true, 'oidc_issuer' => 'https://idp.example.com/realms/externa', 'oidc_client_id' => 'externa-app',
        'oidc_client_secret' => Crypt::encryptString('fake-client-secret'), 'oidc_only' => true,
    ]);
    // Password plus authenticator, no passkey: the only way in that SSO-only sign-in leaves.
    $administrator = User::factory()->withTwoFactor()->create()->assignRole(RoleEnum::SuperAdmin->value);

    $this->artisan('externa:reset-factors', ['email' => $administrator->email, '--reason' => 'Checked', '--operator' => 'Admin', '--force' => true])
        ->assertFailed();

    expect($administrator->fresh()->two_factor_confirmed_at)->not->toBeNull()
        ->and($administrator->fresh()->password)->not->toBeNull();
});
