<?php

declare(strict_types=1);

use App\Jobs\SendPasswordResetLinkJob;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\AccountRecoveredNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Qiick\Access\Contracts\PrincipalDirectoryContract;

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

test('a reset request answers the same for known, throttled and unknown addresses', function () {
    Notification::fake();
    $user = User::factory()->create();

    foreach ([$user->email, $user->email, 'nobody@example.com'] as $email) {
        $this->from(route('password.request'))
            ->post(route('password.email'), ['email' => $email])
            ->assertRedirect(route('password.request'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('passwords.sent'))
            ->assertSessionMissing('_old_input');
    }

    foreach ([$user->email, 'nobody@example.com'] as $email) {
        $this->postJson(route('password.email'), ['email' => $email])
            ->assertOk()
            ->assertExactJson(['message' => __('passwords.sent')]);
    }

    Notification::assertSentToTimes($user, ResetPassword::class, 1);
});

test('a reset request leaves the account lookup, token and mail to an encrypted job', function () {
    Queue::fake();
    $user = User::factory()->create(['email' => 'known@example.com']);

    foreach (['Known@example.com', 'nobody@example.com'] as $email) {
        $this->post(route('password.email'), ['email' => $email])->assertSessionHasNoErrors();
    }

    expect(Queue::pushed(SendPasswordResetLinkJob::class)->pluck('email')->all())
        ->toBe([$user->email, 'nobody@example.com'])
        ->and(Queue::pushed(SendPasswordResetLinkJob::class)->first())->toBeInstanceOf(ShouldBeEncrypted::class);
    $this->assertDatabaseEmpty('password_reset_tokens');
});

test('the queued reset mail keeps the language of the request', function () {
    $user = User::factory()->create();
    $locales = [];
    Event::listen(NotificationSending::class, function () use (&$locales): void {
        $locales[] = App::getLocale();
    });

    (new SendPasswordResetLinkJob($user->email, 'it'))->handle();

    expect($locales)->toBe(['it'])->and(App::getLocale())->toBe('en');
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
            ->assertRedirect(route('login'))
            ->assertSessionHas('inertia.clear_history', true);

        return true;
    });
});

test('mailbox recovery keeps sign-in factors and revokes older access credentials', function () {
    $user = User::factory()->withTwoFactor()->create();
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
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and($user->canSignInWithPasskey())->toBeTrue()
        ->and((bool) $passkey->fresh()->getRawOriginal('is_pending_sso_link_revocation'))->toBeTrue()
        ->and($key->fresh()->revoked_at)->not->toBeNull();

    // An authenticated request from before recovery has no current session version.
    $this->actingAs($user)->getJson(route('profile.edit'))->assertUnauthorized();

});

test('a repeated reset revokes newly issued personal keys and leaves separate principals active', function () {
    Notification::fake();
    config(['session.driver' => 'database']);
    $user = User::factory()->create(['is_password_set_by_email_reset' => true]);
    $startFreshBrowser = function (): void {
        app('auth')->forgetGuards();
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
    };
    $secondBrowser = $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $sessionCookie = $secondBrowser->getCookie(config()->string('session.cookie'), false);
    $previousSessionId = DB::table('sessions')->where('user_id', $user->id)->soleValue('id');
    $startFreshBrowser();

    $key = ApiKey::factory()->create(['owner_id' => $user->id]);
    $principals = app(PrincipalDirectoryContract::class);
    $owner = $principals->forMember($user, Organisation::DEFAULT_ID);
    $service = $principals->createService('service', Organisation::DEFAULT_ID, 'Integration', $owner);
    $serviceKey = ApiKey::factory()->create([
        'created_by' => $user->id,
        'owner_principal_id' => $service->id,
        'organisation_id' => Organisation::DEFAULT_ID,
    ]);
    $organisationKey = ApiKey::factory()->create(['created_by' => $user->id, 'organisation_id' => Organisation::DEFAULT_ID]);

    $this->post(route('password.update'), [
        'token' => Password::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'harbour-lantern-copper',
        'password_confirmation' => 'harbour-lantern-copper',
    ])->assertSessionHasNoErrors();

    expect($key->fresh()->revoked_at)->not->toBeNull()
        ->and($key->fresh()->revoked_by)->toBe($user->id)
        ->and($serviceKey->fresh()->revoked_at)->toBeNull()
        ->and($organisationKey->fresh()->revoked_at)->toBeNull()
        ->and($service->fresh()->deactivated_at)->toBeNull();
    $this->assertDatabaseHas('activity_log', ['event' => 'api_key_revoked', 'subject_id' => $key->id, 'causer_id' => $user->id]);
    $this->assertDatabaseMissing('sessions', ['id' => $previousSessionId]);
    Notification::assertSentOnDemand(AccountRecoveredNotification::class);

    $startFreshBrowser();
    $this->withCredentials()->withUnencryptedCookie($sessionCookie->getName(), $sessionCookie->getValue())
        ->getJson(route('profile.edit'))->assertUnauthorized();
});

test('the new password still requires the enrolled TOTP factor', function (bool $hasVerifiedEmail) {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());
    $factory = User::factory()->withTwoFactor();
    $user = ($hasVerifiedEmail ? $factory : $factory->unverified())->create();
    $secret = $user->two_factor_secret;
    $codes = $user->two_factor_recovery_codes;
    $confirmedAt = $user->two_factor_confirmed_at;

    $response = $this->post(route('password.update'), [
        'token' => Password::broker()->createToken($user),
        'email' => $user->email,
        'password' => 'harbour-lantern-copper',
        'password_confirmation' => 'harbour-lantern-copper',
    ]);

    if ($hasVerifiedEmail) {
        $response->assertSessionHasNoErrors();
    } else {
        $response->assertSessionHasErrors('email');
    }

    $this->post(route('login.store'), ['email' => $user->email, 'password' => $hasVerifiedEmail ? 'harbour-lantern-copper' : 'password'])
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
