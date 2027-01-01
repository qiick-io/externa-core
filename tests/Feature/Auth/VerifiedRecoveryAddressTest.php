<?php

declare(strict_types=1);

use App\Ai\Tools\ManageUsers;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Jobs\SendPasswordResetLinkJob;
use App\Models\Role;
use App\Models\User;
use App\Notifications\PreviousEmailNoticeNotification;
use App\Notifications\VerifyChangedEmailNotification;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Tools\Request as ToolRequest;

it('queues a verification link for a new administrator-created account', function (bool $usesTool): void {
    Notification::fake();
    $this->confirmSensitiveRequests();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $administrator = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanCreateUsers->value]);
    $administrator->assignRole(RoleEnum::SuperAdmin->value);
    $administrator->assignRole(RoleEnum::Reader->value);
    $this->actingAs($administrator)->withSession(['auth.password_confirmed_at' => now()->unix()]);

    $attributes = ['first_name' => 'New user', 'email' => 'new-user@example.com'];

    if ($usesTool) {
        config(['ai.tools.destructive_enabled' => true]);
        $result = (string) (new ManageUsers)->handle(new ToolRequest(['action' => 'create', ...$attributes]));
        expect($result)->toContain('"ok": true');
    } else {
        $attributes['password'] = 'initial-password';
        $attributes['role_ids'] = [Role::findOrCreate(RoleEnum::Reader->value, 'web')->id];
        $this->post(route('users.store'), $attributes)->assertSessionHasNoErrors()->assertRedirect(route('users.index'));
    }

    $user = User::query()->where('email', $attributes['email'])->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentOnDemand(VerifyChangedEmailNotification::class,
        fn ($notice, $channels, $notifiable) => $notifiable->routeNotificationFor('mail') === $user->email && $notice->afterCommit);
    Notification::assertSentOnDemandTimes(VerifyChangedEmailNotification::class);
    Notification::assertNotSentTo(new AnonymousNotifiable, PreviousEmailNoticeNotification::class);

    $notice = Notification::sent(new AnonymousNotifiable, VerifyChangedEmailNotification::class)->first();
    $link = $notice->toMail(new AnonymousNotifiable)->actionUrl;

    $this->post(route('logout'))->assertRedirect();
    $this->get($link)->assertInertia(fn (Assert $page) => $page->component('auth/verify-email')->where('isConfirmingAddress', true));
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse();
    $this->post(route('verification.changed-email', $user))->assertForbidden();
    $this->post($link)->assertRedirect(route('login'));
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
})->with(['Users page' => [false], 'management tool' => [true]]);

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
    $this->confirmSensitiveRequests();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $administrator = User::factory()->create();
    $administrator->assignRole(RoleEnum::SuperAdmin->value);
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
    $this->post($links[0])->assertForbidden();
    $this->get($links[1])->assertInertia(fn (Assert $page) => $page->component('auth/verify-email')->where('isConfirmingAddress', true));
    expect($user->refresh()->hasVerifiedEmail())->toBeFalse();
    $this->post($links[1])->assertRedirect(route('login'))
        ->assertSessionHas('status', __('Your email address has been verified.'));
    $this->assertGuest();
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
});
