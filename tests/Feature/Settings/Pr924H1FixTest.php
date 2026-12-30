<?php

declare(strict_types=1);

/**
 * H1 regression: SSO re-auth must reach the authenticated step-up route, not guest bounce.
 */

use App\Http\Middleware\RequireRecentAuthenticationMiddleware;
use App\Http\Middleware\ThrottleAuthSensitiveMiddleware;
use App\Models\User;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Crypt;
use Laravel\Fortify\Features;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Testing\FakeIdentityProvider;

beforeEach(function (): void {
    $this->withoutVite();
});

test('H1 unstamped sso-only session redirects to login when oidc is off', function (): void {
    $user = User::factory()->create(['password' => null]);

    $this->actingAs($user)->get(route('sessions.index'))->assertRedirect(route('login'));
    $this->assertAuthenticatedAs($user);
});

test('H1 unstamped sso-only session redirects to authenticated step-up when oidc is on', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->withoutMiddleware(ThrottleAuthSensitiveMiddleware::class);

    $issuer = 'https://idp.example.com/realms/externa';
    FakeIdentityProvider::fake(issuer: $issuer, clientId: 'externa-app');
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'oidc_enabled' => true,
        'oidc_issuer' => $issuer,
        'oidc_client_id' => 'externa-app',
        'oidc_client_secret' => Crypt::encryptString('fake-client-secret'),
        'oidc_button_label' => 'SSO',
        'oidc_jit_provisioning' => false,
        'oidc_auto_link' => false,
        'oidc_only' => false,
    ]);

    $user = User::factory()->create(['password' => null]);
    UserIdentity::query()->create(['user_id' => $user->id, 'issuer' => $issuer, 'subject' => 'sub-h1']);

    $this->actingAs($user)
        ->get(route('sessions.index'))
        ->assertRedirect(route('oidc.step-up'));

    $this->assertAuthenticatedAs($user);
});

test('H1b expired sso stamp redirects to step-up when oidc is on', function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->withoutMiddleware(ThrottleAuthSensitiveMiddleware::class);

    $issuer = 'https://idp.example.com/realms/externa';
    FakeIdentityProvider::fake(issuer: $issuer, clientId: 'externa-app');
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'oidc_enabled' => true,
        'oidc_issuer' => $issuer,
        'oidc_client_id' => 'externa-app',
        'oidc_client_secret' => Crypt::encryptString('fake-client-secret'),
        'oidc_button_label' => 'SSO',
        'oidc_jit_provisioning' => false,
        'oidc_auto_link' => false,
        'oidc_only' => false,
    ]);

    $user = User::factory()->create(['password' => null]);
    UserIdentity::query()->create(['user_id' => $user->id, 'issuer' => $issuer, 'subject' => 'sub-h1b']);

    $this->actingAs($user)
        ->withSession([RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY => time() - 20000])
        ->get(route('sessions.index'))
        ->assertRedirect(route('oidc.step-up'));

    $this->assertAuthenticatedAs($user);
});

test('control fresh sso stamp opens sessions but not two-factor', function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());
    $user = User::factory()->create(['password' => null]);
    $stamp = [RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY => time()];
    $this->actingAs($user)->withSession($stamp)->get(route('sessions.index'))->assertOk();
    $this->actingAs($user)->withSession($stamp)->post(route('two-factor.enable'))->assertRedirect(route('password.confirm'));
    expect($user->refresh()->two_factor_secret)->toBeNull();
});

test('control sso stamp does not help a password user', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)
        ->withSession([RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY => time()])
        ->get(route('sessions.index'))
        ->assertRedirect(route('password.confirm'));
});
