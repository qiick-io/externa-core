<?php

declare(strict_types=1);

/**
 * H1 end-to-end: authenticated OIDC step-up, callback SSO stamp, and SSO+2FA stamp.
 */

use App\Http\Controllers\Auth\OidcStepUpController;
use App\Http\Middleware\RequireRecentAuthenticationMiddleware;
use App\Http\Middleware\ThrottleAuthSensitiveMiddleware;
use App\Models\User;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Features;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\StepUpAuthenticationService;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Tests\Support\StepUpLockoutFixture;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->withoutVite();
    $this->withoutMiddleware(ThrottleAuthSensitiveMiddleware::class);

    $this->issuer = 'https://idp.example.com/realms/externa';
    $this->idp = FakeIdentityProvider::fake(issuer: $this->issuer, clientId: 'externa-app');
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'oidc_enabled' => true,
        'oidc_issuer' => $this->issuer,
        'oidc_client_id' => 'externa-app',
        'oidc_client_secret' => Crypt::encryptString('fake-client-secret'),
        'oidc_button_label' => 'SSO',
        'oidc_jit_provisioning' => false,
        'oidc_auto_link' => false,
        'oidc_only' => false,
    ]);
    $this->user = User::factory()->create(['password' => null]);
    UserIdentity::query()->create([
        'user_id' => $this->user->id,
        'issuer' => $this->issuer,
        'subject' => 'sub-1',
        'email_at_link' => $this->user->email,
    ]);
});

test('control oidc callback stamps sso key only, sessions opens, two-factor stays closed', function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    $url = (string) $this->get(route('oidc.redirect'))->headers->get('Location');
    $this->get($this->idp->authorize($url, ['sub' => 'sub-1']))->assertRedirect();
    $this->assertAuthenticatedAs($this->user);
    expect(session(RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeInt()
        ->and(session('auth.password_confirmed_at'))->toBeNull();
    $this->get(route('sessions.index'))->assertOk();
    $this->post(route('two-factor.enable'))->assertRedirect(route('password.confirm'));
    expect($this->user->refresh()->two_factor_secret)->toBeNull();
});

test('H1 after the timeout step-up reaches the IdP and callback restores sessions', function (): void {
    $lockout = new StepUpLockoutFixture($this->user);
    $readFailures = fn (): ?int => $lockout->failures(StepUpMethodEnum::IdentityProvider);
    $lockout->lock(StepUpMethodEnum::IdentityProvider);

    $url = (string) $this->get(route('oidc.redirect'))->headers->get('Location');
    $this->get($this->idp->authorize($url, ['sub' => 'sub-1']));
    expect($readFailures())->toBe(StepUpLockoutFixture::FAILURES);
    $this->travel(4)->hours();

    $this->get(route('sessions.index'))->assertRedirect(route('oidc.step-up'));

    $stepUp = $this->get(route('oidc.step-up'));
    $stepUp->assertRedirect();
    $authorizationUrl = (string) $stepUp->headers->get('Location');
    $stepUpSession = session(OidcStepUpController::SESSION_KEY);
    expect($authorizationUrl)->toContain('idp.example.com')
        ->and($stepUpSession)->toBeArray()
        ->and($stepUpSession['user_id'] ?? null)->toBe($this->user->id)
        ->and($stepUpSession['started_at'] ?? null)->toBeInt();

    parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $query);
    expect($query['prompt'] ?? null)->toBe('login')
        ->and($query['max_age'] ?? null)->toBe('0');

    DB::transaction(function () use ($authorizationUrl, $readFailures): void {
        $this->get($this->idp->authorize($authorizationUrl, ['sub' => 'sub-1']))->assertRedirect();
        expect($readFailures())->toBe(StepUpLockoutFixture::FAILURES);
    });

    $this->assertAuthenticatedAs($this->user);
    expect(session(RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeInt()
        ->and(session(OidcStepUpController::SESSION_KEY))->toBeNull();
    $this->get(route('sessions.index'))->assertOk();
    expect($readFailures())->toBeNull();
});

test('H1 step-up callback refuses a different IdP subject', function (): void {
    $other = User::factory()->create(['password' => null]);
    UserIdentity::query()->create([
        'user_id' => $other->id,
        'issuer' => $this->issuer,
        'subject' => 'sub-other',
        'email_at_link' => $other->email,
    ]);

    $this->actingAs($this->user);
    $stepUp = $this->get(route('oidc.step-up'))->assertRedirect();
    $authorizationUrl = (string) $stepUp->headers->get('Location');

    $this->get($this->idp->authorize($authorizationUrl, ['sub' => 'sub-other']))
        ->assertRedirect(route('login'));

    expect(session(RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
});

test('sso in-app two-factor completion stamps the sso recency key', function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $this->user->forceFill([
        'password' => 'password',
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $lockout = new StepUpLockoutFixture($this->user);
    $lockout->lock(StepUpMethodEnum::Password);
    $lockout->lock(StepUpMethodEnum::RecoveryCode);

    $url = (string) $this->get(route('oidc.redirect'))->headers->get('Location');
    $this->get($this->idp->authorize($url, ['sub' => 'sub-1']))
        ->assertRedirect(route('two-factor.login'));

    expect(session(RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
    $this->assertGuest();

    $this->post(route('two-factor.login.store'), [
        'recovery_code' => 'recovery-code-1',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($this->user);
    expect(session(RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeInt()
        ->and(session('auth.password_confirmed_at'))->toBeNull();
    expect($lockout->failures(StepUpMethodEnum::Password))->toBe(StepUpLockoutFixture::FAILURES)
        ->and($lockout->failures(StepUpMethodEnum::RecoveryCode))->toBeNull();
});

test('completing an expired SSO second-factor challenge leaves the password lockout in place', function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    $this->user->forceFill([
        'password' => 'password',
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-1'])),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $lockout = new StepUpLockoutFixture($this->user);
    $lockout->lock(StepUpMethodEnum::Password);
    $lockout->lock(StepUpMethodEnum::RecoveryCode);

    $url = (string) $this->get(route('oidc.redirect'))->assertRedirect()->headers->get('Location');
    $this->get($this->idp->authorize($url, ['sub' => 'sub-1']))
        ->assertRedirect(route('two-factor.login'));

    $this->travel(11)->minutes();

    $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1'])->assertRedirect();

    expect($lockout->failures(StepUpMethodEnum::RecoveryCode))->toBeNull()
        ->and($lockout->failures(StepUpMethodEnum::Password))->toBe(StepUpLockoutFixture::FAILURES);
});

test('password login two-factor completion does not stamp the sso recency key', function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    Features::twoFactorAuthentication([
        'confirm' => true,
        'confirmPassword' => true,
    ]);

    $passwordUser = User::factory()->create([
        'two_factor_secret' => encrypt('test-secret'),
        'two_factor_recovery_codes' => encrypt(json_encode(['recovery-code-2'])),
        'two_factor_confirmed_at' => now(),
    ]);

    $this->post(route('login.store'), [
        'email' => $passwordUser->email,
        'password' => 'password',
    ])->assertRedirect(route('two-factor.login'));

    $this->post(route('two-factor.login.store'), [
        'recovery_code' => 'recovery-code-2',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($passwordUser);
    expect(session(RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
});

test('a later login event cannot reuse the previous SSO identity as fresh confirmation', function (): void {
    $url = (string) $this->get(route('oidc.redirect'))->assertRedirect()->headers->get('Location');
    $this->get($this->idp->authorize($url, ['sub' => 'sub-1']))->assertRedirect();
    $this->assertAuthenticatedAs($this->user);

    $session = request()->session();
    expect(app(StepUpAuthenticationService::class)->ssoSessionIdentity($session)?->subject)->toBe('sub-1');
    $session->forget(RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY);

    $challenge = app('router')->getRoutes()->getByName('two-factor.login.store');
    request()->setRouteResolver(fn () => $challenge);
    event(new Login('web', $this->user, false));

    expect($session->get(RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
});
