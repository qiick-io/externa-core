<?php

declare(strict_types=1);

use App\Http\Middleware\RequireSensitiveIdentityMiddleware;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

beforeEach(function (): void {
    $this->withoutVite();
});

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk();
});

test('profile information can be updated with fleet fields', function () {
    $user = User::factory()->create([
        'locale' => 'en',
        'timezone' => 'UTC',
    ]);

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test@example.com',
            'username' => 'Test.User',
            'locale' => 'it',
            'timezone' => 'Europe/Rome',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->first_name)->toBe('Test')
        ->and($user->last_name)->toBe('User')
        ->and($user->email)->toBe('test@example.com')
        ->and($user->username)->toBe('test.user')
        ->and($user->locale)->toBe('it')
        ->and($user->timezone)->toBe('Europe/Rome')
        ->and($user->email_verified_at)->toBeNull();
    expect($user->hasVerifiedEmail())->toBeFalse();
});

test('profile keeps every previously existing identity field when saving', function () {
    $user = User::factory()->create([
        'first_name' => 'Ada',
        'last_name' => 'Lovelace',
        'email' => 'ada@example.com',
        'username' => 'ada',
        'locale' => 'en',
        'timezone' => 'UTC',
    ]);

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => 'ada@example.com',
            'username' => 'ada',
            'locale' => 'en',
            'timezone' => 'UTC',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->first_name)->toBe('Ada')
        ->and($user->last_name)->toBe('Lovelace')
        ->and($user->email)->toBe('ada@example.com')
        ->and($user->username)->toBe('ada')
        ->and($user->locale)->toBe('en')
        ->and($user->timezone)->toBe('UTC')
        ->and($user->email_verified_at)->not->toBeNull();
});

test('last name may be empty on profile update', function () {
    $user = User::factory()->create(['last_name' => 'WasRequired']);

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Only',
            'last_name' => '',
            'email' => $user->email,
            'username' => null,
            'locale' => 'en',
            'timezone' => 'UTC',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->last_name)->toBeNull();
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->withTwoFactor()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => $user->email,
            'locale' => 'en',
            'timezone' => 'UTC',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email_verified_at)->not->toBeNull()
        ->and($user->hasEnabledTwoFactorAuthentication())->toBeTrue();
});

test('changing your profile email clears the previous sign-in factors', function () {
    $this->withoutMiddleware(RequireSensitiveIdentityMiddleware::class);
    $user = User::factory()->withTwoFactor()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Profile key',
        'credential_id' => 'profile-email-key',
        'credential' => ['publicKeyCredentialId' => 'profile-email-key'],
    ]);

    $this->actingAs($user)->patch(route('profile.update'), [
        'first_name' => $user->first_name,
        'email' => 'updated@example.test',
        'locale' => 'en',
        'timezone' => 'UTC',
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email)->toBe('updated@example.test')
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->two_factor_secret)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($passkey->fresh())->toBeNull();
    $this->get(route('profile.edit'))->assertOk();
});

test('user can delete their account', function () {
    $this->confirmSensitiveRequests();
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete(route('profile.destroy'), [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'));

    $this->assertGuest();
    $this->assertModelMissing($user);
});

test('a fresh identity confirmation is required to delete the account', function () {
    $this->confirmSensitiveRequests(false);
    $user = User::factory()->create();

    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id]);
    $challenge = $this->deleteJson(route('profile.destroy'))
        ->assertStatus(423)->assertJsonPath('code', 'identity_confirmation_required');
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $challenge->json('context'),
        'method' => 'password',
    ])->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt,
        'password' => 'wrong-password',
    ])->assertUnprocessable()->assertJsonPath('code', 'step_up_verification_failed');

    expect($user->refresh()->trashed())->toBeFalse();
});
