<?php

use App\Jobs\SendPasswordResetLinkJob;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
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

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'))
            ->assertSessionHas('inertia.clear_history', true);

        return true;
    });
});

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
