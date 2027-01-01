<?php

declare(strict_types=1);

use App\Http\Middleware\RequireRecentAuthenticationMiddleware;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;

beforeEach(function (): void {
    $this->withoutVite();
});

/**
 * Account → Security and Sessions must require a recent password confirmation
 * (fleet RequirePassword), matching Excubia/Signaculum/Instituta.
 */
test('security settings redirect to password confirmation without a recent confirmation', function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('security.edit'))
        ->assertRedirect(route('password.confirm'));
});

test('security settings render when password was recently confirmed', function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('security.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('settings/security'));
});

test('sessions index redirects to password confirmation without a recent confirmation', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('sessions.index'))
        ->assertRedirect(route('password.confirm'));
});

test('sessions index renders when password was recently confirmed', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('sessions.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/sessions')
            ->has('sessions'));
});

test('sessions destroy-others requests confirmation for the specific action without a recent confirmation', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->deleteJson(route('sessions.destroy-others'))
        ->assertStatus(423)
        ->assertJsonPath('code', 'identity_confirmation_required')
        ->assertJsonPath('purpose', 'sessions.destroy-others');
});

test('sso-only user reaches sessions with an sso stamp without the password confirmation form', function (): void {
    $user = User::factory()->create(['password' => null]);

    $this->actingAs($user)
        ->withSession([RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY => time()])
        ->get(route('sessions.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('settings/sessions'));
});

test('sso-only user without an sso stamp is not auto-confirmed on sessions', function (): void {
    $user = User::factory()->create(['password' => null]);

    $this->actingAs($user)
        ->get(route('sessions.index'))
        ->assertRedirect(route('login'));

    expect(session()->get('auth.password_confirmed_at'))->toBeNull()
        ->and(session()->get(RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
});

test('password user still redirects to password confirmation without a recent confirmation', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('sessions.index'))
        ->assertRedirect(route('password.confirm'));
});
