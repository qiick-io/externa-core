<?php

declare(strict_types=1);

/**
 * Regression coverage for the second #924 review (G1, G3, G4).
 * Each case asserts the fixed behaviour.
 */

use App\Http\Middleware\RequireRecentAuthenticationMiddleware;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Features;

beforeEach(function (): void {
    $this->withoutVite();
});

/**
 * G1: visiting Sessions must not unlock Fortify password.confirm routes (2FA / passkeys).
 */
test('G1 sessions page visit does not unlock two-factor management for an sso session', function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    $user = User::factory()->create(['password' => null]);
    $ssoStamp = [RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY => time()];

    $this->actingAs($user)
        ->post(route('two-factor.enable'))
        ->assertRedirect(route('password.confirm'));

    $this->actingAs($user)
        ->withSession($ssoStamp)
        ->get(route('sessions.index'))
        ->assertOk();

    $this->actingAs($user)
        ->withSession($ssoStamp)
        ->post(route('two-factor.enable'))
        ->assertRedirect(route('password.confirm'));

    expect($user->refresh()->two_factor_secret)->toBeNull();
});

/**
 * G3: an expired SSO stamp redirects to re-authentication without logging the user out on GET.
 */
test('G3 expired sso stamp redirects to login without logging out on GET', function (): void {
    $user = User::factory()->create(['password' => null]);

    $this->actingAs($user)
        ->withSession([
            RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY => time() - 20000,
        ])
        ->get(route('sessions.index'))
        ->assertRedirect(route('login'));

    $this->assertAuthenticatedAs($user);
});

/**
 * Control: a user WITH a password is never stamped by a plain login.
 */
test('control password user is not stamped at login and stays behind the confirm form', function (): void {
    $user = User::factory()->create();

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    $this->get(route('sessions.index'))->assertRedirect(route('password.confirm'));
    $this->post(route('two-factor.enable'))->assertRedirect(route('password.confirm'));
});

/**
 * G4: a case-only username change returns a clear validation error and keeps the stored casing.
 */
test('G4 case-only username change from profile returns a validation error', function (): void {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['username' => 'Alice']);
    $user->refresh();

    $this->actingAs($user)->patch(route('profile.update'), [
        'first_name' => $user->first_name,
        'last_name' => $user->last_name,
        'email' => $user->email,
        'username' => 'alice',
        'locale' => 'en',
        'timezone' => 'UTC',
    ])->assertSessionHasErrors('username');

    expect($user->refresh()->username)->toBe('Alice');
});
