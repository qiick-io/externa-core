<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\PreviousEmailNoticeNotification;
use App\Notifications\VerifyChangedEmailNotification;
use Illuminate\Support\Facades\Notification;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get(route('profile.edit'));

    $response->assertOk();
});

test('profile information can be updated', function () {
    Notification::fake();
    $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    $user = User::factory()->create();
    $previousEmail = $user->email;

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    $user->refresh();

    expect($user->first_name)->toBe('Test');
    expect($user->last_name)->toBe('User');
    expect($user->email)->toBe('test@example.com');
    expect($user->email_verified_at)->toBeNull();
    Notification::assertSentOnDemand(PreviousEmailNoticeNotification::class,
        fn ($notice, $channels, $notifiable) => $notifiable->routeNotificationFor('mail') === $previousEmail && $notice->afterCommit);
    Notification::assertSentOnDemand(VerifyChangedEmailNotification::class,
        fn ($notice, $channels, $notifiable) => $notifiable->routeNotificationFor('mail') === $user->email && $notice->afterCommit);
});

test('email verification status is unchanged when the email address is unchanged', function () {
    Notification::fake();
    $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Test',
            'last_name' => 'User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->email_verified_at)->not->toBeNull();
    Notification::assertNothingSent();
});

test('user can delete their account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->delete(route('profile.destroy'), [
            'password' => 'password',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('home'))
        ->assertSessionHas('inertia.clear_history', true);

    $this->assertGuest();
    // SoftDeletes: fresh() bypasses global scopes, so assert via the default query.
    expect(User::query()->find($user->id))->toBeNull();
    expect($user->fresh()->trashed())->toBeTrue();
});

test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from(route('profile.edit'))
        ->delete(route('profile.destroy'), [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrors('password')
        ->assertRedirect(route('profile.edit'));

    expect($user->fresh())->not->toBeNull();
});
