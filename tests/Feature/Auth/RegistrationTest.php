<?php

use App\Models\User;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;

beforeEach(function () {
    $this->skipUnlessFortifyFeature(Features::registration());
    $this->withoutVite();

    app(SettingsRepositoryService::class)->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'registration_enabled',
        true,
    );
});

test('registration screen can be rendered', function () {
    $response = $this->get(route('register'));

    $response->assertOk();
});

test('new users can register and must verify their email', function () {
    Notification::fake();

    $response = $this->post(route('register.store'), [
        'first_name' => 'Test',
        'last_name' => 'User',
        'email' => 'test@example.com',
        'password' => 'harbour-lantern-copper',
        'password_confirmation' => 'harbour-lantern-copper',
    ]);

    $user = User::query()->where('email', 'test@example.com')->sole();
    $this->assertAuthenticatedAs($user);
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmail::class);
    $response->assertRedirect(route('dashboard', absolute: false));
    $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));
});
