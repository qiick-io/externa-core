<?php

use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyFeature(Features::emailVerification());
    $this->withoutVite();
});

test('email verification screen can be rendered', function () {
    $user = User::factory()->unverified()->create();

    $response = $this->actingAs($user)->get(route('verification.notice'));

    $response->assertOk();
});

test('an upgrading super-admin keeps web access without local ownership proof', function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $user = User::factory()->create([
        'is_email_verification_exempt' => true,
        'email_ownership_verified_at' => null,
    ])->assignRole(RoleEnum::SuperAdmin->value);

    expect($user->hasVerifiedEmail())->toBeFalse();
    $this->actingAs($user)->get(route('dashboard'))->assertOk();
});

test('operator verification clears earlier passkeys, TOTP and recovery codes', function () {
    $user = User::factory()->unverified()->withTwoFactor()->create();
    $key = ApiKey::factory()->create(['owner_id' => $user->id]);
    $passkey = $user->passkeys()->create([
        'name' => 'Earlier key',
        'credential_id' => 'earlier-operator-recovery-key',
        'credential' => ['publicKeyCredentialId' => 'earlier-operator-recovery-key'],
    ]);

    $this->artisan('externa:verify-user-email', ['email' => $user->email])
        ->expectsConfirmation('Have you confirmed control of the current mailbox and approved clearing earlier factors, ending sessions, and revoking personal API keys and connected apps covered by recovery?', 'no')
        ->assertFailed();
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();

    $this->artisan('externa:verify-user-email', ['email' => $user->email, '--force' => true])
        ->assertSuccessful();
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue()
        ->and($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($passkey->fresh())->toBeNull()
        ->and($key->fresh()->revoked_at)->not->toBeNull();
});

test('operator verification keeps factors on an already verified account', function () {
    $user = User::factory()->withTwoFactor()->create();

    $this->artisan('externa:verify-user-email', ['email' => $user->email, '--force' => true])
        ->expectsOutput('The current address is already verified.')
        ->assertSuccessful();

    expect($user->refresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
});

test('email can be verified before enrolling a required second factor', function () {
    app(SettingsRepositoryService::class)->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'two_factor_required',
        true,
    );
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('verification.notice'));
    $this->get(route('verification.notice'))->assertOk();
    $verificationUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]);

    $this->get($verificationUrl)->assertRedirect();
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $this->get(route('dashboard'))->assertRedirect(route('security.edit'));
});

test('first email verification keeps confirmed TOTP and discards unfinished setup', function (bool $isConfirmed) {
    $user = User::factory()->unverified()->withTwoFactor()->create($isConfirmed ? [] : ['two_factor_confirmed_at' => null]);
    $previousSecret = $user->two_factor_secret;
    $previousRecoveryCodes = $user->two_factor_recovery_codes;
    $verificationUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]);

    $this->actingAs($user)->get($verificationUrl)->assertRedirect(route('dashboard', absolute: false).'?verified=1');

    expect($user->refresh()->hasVerifiedEmail())->toBeTrue()
        ->and($user->two_factor_secret)->toBe($isConfirmed ? $previousSecret : null)
        ->and($user->two_factor_recovery_codes)->toBe($isConfirmed ? $previousRecoveryCodes : null)
        ->and($user->hasEnabledTwoFactorAuthentication())->toBe($isConfirmed);
})->with([true, false]);

test('email can be verified', function () {
    $user = User::factory()->unverified()->create();

    Event::fake();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)],
    );

    $response = $this->actingAs($user)->get($verificationUrl);

    Event::assertDispatched(Verified::class);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
    $response->assertRedirect(route('dashboard', absolute: false).'?verified=1');
});

test('email is not verified with invalid hash', function () {
    $user = User::factory()->unverified()->create();

    Event::fake();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1('wrong-email')],
    );

    $this->actingAs($user)->get($verificationUrl);

    Event::assertNotDispatched(Verified::class);
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('email is not verified with invalid user id', function () {
    $user = User::factory()->unverified()->create();

    Event::fake();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        // Never the user's own id (a fixed id like 123 could collide under parallel runs).
        ['id' => $user->id + 1, 'hash' => sha1($user->email)],
    );

    $this->actingAs($user)->get($verificationUrl);

    Event::assertNotDispatched(Verified::class);
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

test('verified user is redirected to dashboard from verification prompt', function () {
    $user = User::factory()->create();

    Event::fake();

    $response = $this->actingAs($user)->get(route('verification.notice'));

    Event::assertNotDispatched(Verified::class);
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('already verified user visiting verification link is redirected without firing event again', function () {
    $user = User::factory()->create();

    Event::fake();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)],
    );

    $this->actingAs($user)->get($verificationUrl)
        ->assertRedirect(route('dashboard', absolute: false).'?verified=1');

    Event::assertNotDispatched(Verified::class);
    expect($user->fresh()->hasVerifiedEmail())->toBeTrue();
});
