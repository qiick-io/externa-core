<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyFeature(Features::resetPasswords());
});

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

test('reset password screen shares the password guidance and its minimum', function () {
    // @qiick/password-input reads both top-level props under every new-password field.
    $this->get(route('password.reset', ['token' => 'any-token']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('passwordGuidance', 'Use at least 15 characters, up to 128. A few unrelated words make a strong password; you do not need symbols or numbers.')
            ->where('passwordMinLength', 15));
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'harbour-lantern-copper',
            'password_confirmation' => 'harbour-lantern-copper',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

test('mailbox recovery keeps sign-in factors and revokes older access credentials', function () {
    $user = User::factory()->unverified()->withTwoFactor()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Old security key',
        'credential_id' => 'credential-before-recovery',
        'credential' => ['publicKeyCredentialId' => 'credential-before-recovery'],
    ]);
    $key = ApiKey::factory()->create(['owner_id' => $user->id]);

    $this->post(route('password.update'), [
        'token' => Password::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'harbour-lantern-copper',
        'password_confirmation' => 'harbour-lantern-copper',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    $user->refresh();
    expect($user->is_password_set_by_email_reset)->toBeTrue()
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and($user->canSignInWithPasskey())->toBeFalse()
        ->and((bool) $passkey->fresh()->getRawOriginal('is_pending_sso_link_revocation'))->toBeTrue()
        ->and($key->fresh()->revoked_at)->not->toBeNull();

    // An authenticated request from before recovery has no current session version.
    $this->actingAs($user)->getJson(route('profile.edit'))->assertUnauthorized();

    expect($user->markEmailAsVerified())->toBeTrue()
        ->and($user->canSignInWithPasskey())->toBeTrue()
        ->and($passkey->fresh())->toBeNull();
});

test('the new password still requires the enrolled TOTP factor', function (bool $hasVerifiedEmail) {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());
    $factory = User::factory()->withTwoFactor();
    $user = ($hasVerifiedEmail ? $factory : $factory->unverified())->create();
    $secret = $user->two_factor_secret;
    $codes = $user->two_factor_recovery_codes;
    $confirmedAt = $user->two_factor_confirmed_at;

    $this->post(route('password.update'), [
        'token' => Password::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'harbour-lantern-copper',
        'password_confirmation' => 'harbour-lantern-copper',
    ])->assertSessionHasNoErrors();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'harbour-lantern-copper'])
        ->assertRedirect(route('two-factor.login'));

    $this->assertGuest();
    expect($user->refresh()->two_factor_secret)->toBe($secret)
        ->and($user->two_factor_recovery_codes)->toBe($codes)
        ->and($user->two_factor_confirmed_at->equalTo($confirmedAt))->toBeTrue();
})->with([true, false]);

test('password cannot be reset with invalid token', function () {
    $user = User::factory()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');
});
