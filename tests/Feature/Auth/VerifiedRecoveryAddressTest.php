<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Jobs\SendPasswordResetLinkJob;
use App\Models\Role;
use App\Models\User;
use App\Notifications\PreviousEmailNoticeNotification;
use App\Notifications\VerifyChangedEmailNotification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

it('answers uniformly and only sends password reset links to verified addresses', function (): void {
    Notification::fake();
    $user = User::factory()->create();
    $user->update(['email' => 'changed@example.com']);

    $pendingResponse = $this->postJson(route('password.email'), ['email' => $user->email]);
    $unknownResponse = $this->postJson(route('password.email'), ['email' => 'unknown@example.com']);

    $pendingResponse->assertOk()->assertExactJson($unknownResponse->json());
    Notification::assertNothingSent();
    expect($user->markEmailAsVerified())->toBeTrue();

    (new SendPasswordResetLinkJob($user->email, 'en'))->handle();

    Notification::assertSentTo($user, ResetPassword::class);
});

it('requires separate verification before recovery and retires reset links issued earlier', function (): void {
    $user = User::factory()->create();
    $originalPassword = $user->password;
    $user->update(['email' => 'changed@example.com']);

    $reset = [
        'email' => $user->email,
        'token' => Password::broker()->createToken($user),
        'password' => 'different-password',
        'password_confirmation' => 'different-password',
    ];

    $this->post(route('password.update'), $reset)->assertSessionHasErrors('email');
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse()
        ->and($user->password)->toBe($originalPassword);

    expect($user->markEmailAsVerified())->toBeTrue();
    $this->post(route('password.update'), $reset)->assertSessionHasErrors('email');
    $reset['token'] = Password::broker()->createToken($user);
    $this->post(route('password.update'), $reset)->assertSessionHasNoErrors()->assertRedirect(route('login'));
});

it('notifies both mailboxes and binds the verification link to the current administrator change', function (): void {
    Notification::fake();
    $administrator = User::factory()->create();
    $administrator->assignRole(Role::findOrCreate(RoleEnum::SuperAdmin->value, 'web'));
    $user = User::factory()->unverified()->create();
    $previousEmail = $user->email;
    $this->actingAs($administrator)->withSession(['auth.password_confirmed_at' => now()->unix()]);

    $this->put(route('users.update', $user), ['email' => 'first-change@example.com'])
        ->assertSessionHasNoErrors()->assertRedirect(route('users.index'));
    $this->put(route('users.update', $user), ['email' => 'latest-change@example.com'])
        ->assertSessionHasNoErrors()->assertRedirect(route('users.index'));
    $this->put(route('users.update', $user), ['email' => 'latest-change@example.com'])
        ->assertSessionHasNoErrors();
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse();

    Notification::assertSentOnDemand(PreviousEmailNoticeNotification::class,
        fn ($notice, $channels, $notifiable) => $notifiable->routeNotificationFor('mail') === $previousEmail);
    Notification::assertSentOnDemandTimes(PreviousEmailNoticeNotification::class, 2);
    Notification::assertSentOnDemandTimes(VerifyChangedEmailNotification::class, 2);

    $links = Notification::sent(new AnonymousNotifiable, VerifyChangedEmailNotification::class)
        ->map(fn (VerifyChangedEmailNotification $notice): string => $notice->toMail(new AnonymousNotifiable)->actionUrl)
        ->all();

    $this->post(route('logout'))->assertRedirect();
    $this->get($links[0])->assertForbidden();
    $this->get($links[1])->assertRedirect(route('login'))
        ->assertSessionHas('status', __('Your email address has been verified.'));
    $this->assertGuest();
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
});
