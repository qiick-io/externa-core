<?php

declare(strict_types=1);

use App\Models\User;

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
    $user = User::factory()->create();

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

    expect($user->refresh()->email_verified_at)->not->toBeNull();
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
        ->assertRedirect(route('home'));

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
