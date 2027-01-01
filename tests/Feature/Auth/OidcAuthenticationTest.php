<?php

declare(strict_types=1);

use App\Ai\Tools\ManageUsers;
use App\Enums\RoleEnum;
use App\Http\Middleware\EnsureActiveBrowserUserMiddleware;
use App\Http\Middleware\RequireSensitiveIdentityMiddleware;
use App\Http\Middleware\ThrottleAuthSensitiveMiddleware;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use App\Notifications\VerifyChangedEmailNotification;
use App\Services\Auth\LegacyOidcSubjectBridgeService;
use App\Services\Auth\OidcBreakGlassPolicyService;
use App\Services\Auth\OidcEmailOwnershipService;
use App\Services\Auth\OidcLegacyImportIssuerService;
use App\Services\Auth\OidcSettingsRepositoryService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use App\Services\Users\UserEmailNormalisationService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Tools\Request;
use Laravel\Fortify\Features;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Data\AuthenticatedIdentityData;
use Qiick\Oidc\Enums\LoginRefusalReasonEnum;
use Qiick\Oidc\Exceptions\LoginRefusedException;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\SsoOnlyModeService;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Tests\TestCase;

/*
 * SSO through qiick/laravel-oidc (#827): Externa's settings, linking, dual-read of oidc_sub,
 * second factor, and SSO-only / break-glass. The IdP is the package's in-memory fake: no network.
 */

const FAKE_ISSUER = 'https://idp.example.com/realms/externa';

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->withoutVite();
    // Do not disable ThrottleRequests: ThrottleAuthSensitiveMiddleware typehints it.
    $this->withoutMiddleware(ThrottleAuthSensitiveMiddleware::class);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function enableOidc(array $overrides = []): void
{
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', array_merge([
        'oidc_enabled' => true,
        'oidc_issuer' => FAKE_ISSUER,
        'oidc_client_id' => 'externa-app',
        'oidc_client_secret' => Crypt::encryptString('fake-client-secret'),
        'oidc_button_label' => 'Company SSO',
        'oidc_jit_provisioning' => false,
        'oidc_auto_link' => false,
        'oidc_only' => false,
    ], $overrides));
}

/**
 * Persist the issuer the legacy import used (required for the dual-read bridge).
 */
function rememberLegacyImportIssuer(string $issuer = FAKE_ISSUER): void
{
    app(OidcLegacyImportIssuerService::class)->remember($issuer);
}

/**
 * @param  array<string, mixed>  $claims
 */
function signInThroughSso(TestCase $testCase, FakeIdentityProvider $identityProvider, array $claims = []): TestResponse
{
    $authorizationUrl = (string) $testCase->get(route('oidc.redirect'))->assertRedirect()->headers->get('Location');

    return $testCase->get($identityProvider->authorize($authorizationUrl, $claims));
}

function linkIdentity(User $user, string $subject, string $issuer = FAKE_ISSUER): UserIdentity
{
    return UserIdentity::query()->create([
        'user_id' => $user->id,
        'issuer' => $issuer,
        'subject' => $subject,
        'email_at_link' => $user->email,
    ]);
}

it('answers 404 on the redirect, callback and back-channel logout routes while SSO is off', function (Closure $arrange) {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    $arrange();

    expect(Config::boolean('oidc.routes.enabled'))->toBeFalse();

    $this->getJson('/auth/oidc/redirect')->assertNotFound();
    $this->getJson('/auth/oidc/callback?state=any&code=any')->assertNotFound();
    $this->postJson('/auth/oidc/backchannel-logout', [
        'logout_token' => $identityProvider->sign($identityProvider->logoutTokenClaims(), ['typ' => 'logout+jwt']),
    ])->assertNotFound();
    $this->getJson('/auth/oidc/logged-out')->assertNotFound();
    $this->get(route('login'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('canUseOidc', false)
        ->where('oidcRedirectUrl', null));
})->with([
    'never configured' => [fn () => null],
    'configured but switched off' => [fn () => enableOidc(['oidc_enabled' => false])],
    'switched on without a client id' => [fn () => enableOidc(['oidc_client_id' => null])],
]);

it('shows the SSO button only when SSO is enabled and fully configured', function () {
    enableOidc();

    $this->get(route('login'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('canUseOidc', true)
        ->where('oidcButtonLabel', 'Company SSO')
        ->where('oidcRedirectUrl', route('oidc.redirect'))
        ->where('isPasswordLoginVisible', true));
});

it('sends the browser to the IdP with PKCE S256 and the settings client id', function () {
    Http::preventStrayRequests();
    FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();

    $location = (string) $this->get(route('oidc.redirect'))->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith(FAKE_ISSUER.'/protocol/openid-connect/auth?')
        ->and($query['client_id'] ?? null)->toBe('externa-app')
        ->and($query['redirect_uri'] ?? null)->toBe(url('/auth/oidc/callback'))
        ->and($query['scope'] ?? null)->toBe('openid profile email')
        ->and($query['code_challenge_method'] ?? null)->toBe('S256');
});

it('signs in the user linked to the identity, whatever the email', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    $user = User::factory()->create(['email' => 'other@example.com']);
    linkIdentity($user, 'sub-abc');

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-abc'])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(UserIdentity::query()->sole()->last_login_at)->not->toBeNull();
});

it('signs in a user who only has a legacy oidc_sub and creates an identity row', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => false]);
    rememberLegacyImportIssuer();
    $user = User::factory()->create([
        'email' => 'legacy@example.com',
        'oidc_sub' => 'sub-legacy-only',
    ]);

    expect(UserIdentity::query()->count())->toBe(0);

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-legacy-only',
        'email' => 'legacy@example.com',
        'email_verified' => true,
    ])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(UserIdentity::query()->sole()->only(['user_id', 'issuer', 'subject']))
        ->toBe(['user_id' => $user->id, 'issuer' => FAKE_ISSUER, 'subject' => 'sub-legacy-only'])
        ->and($user->fresh()->oidc_sub)->toBe('sub-legacy-only');
});

it('prefers an identity row over a legacy oidc_sub on another user', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    $identityOwner = User::factory()->create(['email' => 'owner@example.com']);
    $legacyOwner = User::factory()->create([
        'email' => 'legacy@example.com',
        'oidc_sub' => 'sub-shared',
    ]);
    linkIdentity($identityOwner, 'sub-shared');

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-shared',
        'email' => 'nobody@example.com',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($identityOwner);
    expect(UserIdentity::query()->where('subject', 'sub-shared')->count())->toBe(1)
        ->and($legacyOwner->fresh()->oidc_sub)->toBe('sub-shared');
});

it('links a second identity from another issuer to the same user', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => true]);
    $user = User::factory()->create(['email' => 'multi@example.com']);
    linkIdentity($user, 'sub-first', 'https://other-idp.example.com');

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-second',
        'email' => 'multi@example.com',
        'email_verified' => true,
    ])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(UserIdentity::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and(UserIdentity::query()->where('issuer', FAKE_ISSUER)->where('subject', 'sub-second')->exists())->toBeTrue();
});

it('links an existing user by verified email only with auto-link on', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    $user = User::factory()->create(['email' => 'sso.user@example.com']);

    enableOidc(['oidc_auto_link' => false]);
    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-new',
        'email' => 'sso.user@example.com',
        'email_verified' => true,
    ])->assertRedirect(route('login'));
    $this->assertGuest();

    enableOidc(['oidc_auto_link' => true]);
    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-new',
        'email' => 'sso.user@example.com',
        'email_verified' => true,
    ])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(UserIdentity::query()->sole()->subject)->toBe('sub-new');
});

it('withdraws a password without mailbox proof on the first automatic link', function (bool $isPasswordSetByEmailReset) {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => true]);
    $user = User::factory()->create([
        'email' => 'sso.user@example.com',
        'is_password_set_by_email_reset' => $isPasswordSetByEmailReset,
    ]);
    $password = $user->password;
    $passkey = $user->passkeys()->create([
        'name' => 'Security key',
        'credential_id' => 'credential-before-linking',
        'credential' => ['publicKeyCredentialId' => 'credential-before-linking'],
    ]);

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-new',
        'email' => $user->email,
        'email_verified' => true,
    ])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->password)->toBe($isPasswordSetByEmailReset ? $password : null)
        ->and($passkey->fresh() !== null)->toBe($isPasswordSetByEmailReset);
    $this->get(route('profile.edit'))->assertOk();
})->with([false, true]);

it('retires only the passkeys that predate trusted password recovery when auto-linking', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => true]);
    $user = User::factory()->create([
        'email' => 'sso.user@example.com',
        'is_password_set_by_email_reset' => true,
    ]);
    $earlierPasskey = $user->passkeys()->create([
        'name' => 'Earlier key',
        'credential_id' => 'earlier-sso-key',
        'credential' => ['publicKeyCredentialId' => 'earlier-sso-key'],
    ]);
    $earlierPasskey->forceFill(['is_pending_sso_link_revocation' => true])->save();
    $apiKey = ApiKey::factory()->create(['owner_id' => $user->id]);
    $currentPasskey = $user->passkeys()->create([
        'name' => 'Current key',
        'credential_id' => 'current-sso-key',
        'credential' => ['publicKeyCredentialId' => 'current-sso-key'],
    ]);
    $password = $user->password;

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-new',
        'email' => $user->email,
        'email_verified' => true,
    ])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect($earlierPasskey->fresh())->toBeNull()
        ->and($apiKey->fresh()->revoked_at)->not->toBeNull()
        ->and($currentPasskey->fresh())->not->toBeNull()
        ->and($user->fresh()->password)->toBe($password);
    $this->get(route('profile.edit'))->assertOk();
});

it('keeps the only break-glass passkey when automatic linking would withdraw it', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => true, 'oidc_only' => true]);
    $administrator = User::factory()->create([
        'is_password_set_by_email_reset' => true,
    ])->assignRole(RoleEnum::SuperAdmin->value);
    $passkey = $administrator->passkeys()->create([
        'name' => 'Break-glass key',
        'credential_id' => 'break-glass-sso-key',
        'credential' => ['publicKeyCredentialId' => 'break-glass-sso-key'],
    ]);
    $passkey->forceFill(['is_pending_sso_link_revocation' => true])->save();

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-new',
        'email' => $administrator->email,
        'email_verified' => true,
    ])->assertRedirect(route('login'));

    $this->assertGuest();
    expect($passkey->fresh())->not->toBeNull()
        ->and(UserIdentity::query()->exists())->toBeFalse();
});

it('keeps existing credentials when a required factor prevents automatic SSO sign-in', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => true, 'two_factor_required' => true]);
    $user = User::factory()->create(['email' => 'sso.user@example.com']);
    $password = $user->password;

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-new',
        'email' => $user->email,
        'email_verified' => true,
    ])->assertRedirect(route('login'));

    $this->assertGuest();
    expect($user->fresh()->password)->toBe($password)
        ->and(UserIdentity::query()->exists())->toBeFalse();
});

it('requires local email ownership verification for an automatic link', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => true, 'oidc_jit_provisioning' => true]);
    $user = User::factory()->create([
        'email' => 'sso.user@example.com',
        'email_ownership_verified_at' => null,
    ]);

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-new',
        'email' => $user->email,
        'email_verified' => true,
    ])->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'Verify your local account email before linking it to SSO.']);

    $this->assertGuest();
    expect(UserIdentity::query()->count())->toBe(0);
});

it('requires mailbox proof even with the legacy administrator eligibility flag', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => true]);
    $user = User::factory()->unverified()->create(['is_sso_auto_link_allowed' => true]);

    signInThroughSso($this, $identityProvider, [
        'sub' => 'eligible-subject',
        'email' => $user->email,
        'email_verified' => true,
    ])->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'Verify your local account email before linking it to SSO.']);

    $this->assertGuest();
    expect($user->ssoIdentities()->exists())->toBeFalse();
});

it('requires the mailbox of an administrator-created member to be verified before first SSO sign-in', function (bool $viaTool) {
    config(['session.serialization' => 'json']);
    Notification::fake();
    $this->confirmSensitiveRequests();
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => true]);
    $administrator = User::factory()->create();
    $administrator->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($administrator);
    if ($viaTool) {
        config(['ai.tools.destructive_enabled' => true]);
        $result = (string) (new ManageUsers)->handle(new Request([
            'action' => 'create',
            'first_name' => 'Member',
            'email' => 'provisioned@example.com',
        ]));
        expect($result)->toContain('"ok": true');
    } else {
        $this->post(route('users.store'), [
            'first_name' => 'Member',
            'email' => 'provisioned@example.com',
            'password' => 'harbour-copper-lantern',
            'role_ids' => [Role::factory()->create()->id],
        ])->assertSessionHasNoErrors()->assertRedirect(route('users.index'));
    }
    $user = User::query()->where('email', 'provisioned@example.com')->sole();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentOnDemand(VerifyChangedEmailNotification::class);
    $this->post(route('logout'));

    $providerClaims = ['sub' => 'first-sign-in', 'email' => $user->email, 'email_verified' => true];
    signInThroughSso($this, $identityProvider, $providerClaims)->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'Verify your local account email before linking it to SSO.']);
    $this->assertGuest();
    expect($user->ssoIdentities()->exists())->toBeFalse();

    $verificationUrl = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]);
    $this->actingAs($user)->get($verificationUrl)->assertRedirect();
    expect($user->refresh()->hasVerifiedEmail())->toBeTrue();
    $this->post(route('logout'));

    signInThroughSso($this, $identityProvider, $providerClaims)->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($user->ssoIdentities()->sole()->subject)->toBe('first-sign-in');
})->with([false, true]);

it('keeps SSO sign-in after a matching owner resets the password with auto-link off', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => false, 'oidc_only' => true]);
    $user = User::factory()->create(['email' => 'sso-owner@example.com']);
    linkIdentity($user, 'sso-owner');

    $this->post(route('password.update'), [
        'email' => $user->email,
        'token' => Password::broker()->createToken($user),
        'password' => 'harbour-copper-lantern',
        'password_confirmation' => 'harbour-copper-lantern',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    signInThroughSso($this, $identityProvider, ['sub' => 'sso-owner'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('retries a first sign-in when the same subject was linked concurrently', function (bool $isUniqueError) {
    $user = User::factory()->create(['email' => 'first-login@example.com']);
    linkIdentity($user, 'shared-subject');
    $identity = new AuthenticatedIdentityData(
        issuer: FAKE_ISSUER,
        subject: 'shared-subject',
        claims: ['email' => $user->email, 'email_verified' => true],
        idToken: 'unused',
        accessToken: 'unused',
        sessionId: null,
    );

    $attempts = 0;
    $result = app(OidcEmailOwnershipService::class)->authenticate($identity, function () use (&$attempts, $isUniqueError, $user): User {
        if (++$attempts === 1) {
            if ($isUniqueError) {
                throw new UniqueConstraintViolationException('testing', 'insert into user_identities', [], new RuntimeException('duplicate key'));
            }

            throw new LoginRefusedException(LoginRefusalReasonEnum::LinkedToAnotherIdentity);
        }

        return $user;
    });

    expect($attempts)->toBe(2)->and($result->is($user))->toBeTrue();
})->with([true, false]);

it('confirms sensitive actions for an imported user whose provider asserts email in UserInfo', function (bool $firstSignsIn) {
    $this->confirmSensitiveRequests(false);
    Cache::put('health-badge', ['status' => 'ok', 'label' => 'OK']);
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    $user = User::factory()->create(['email' => 'userinfo@example.com']);
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $link = UserIdentity::query()->create([
        'user_id' => $user->id,
        'issuer' => FAKE_ISSUER,
        'subject' => 'userinfo-subject',
        'link_method' => 'legacy_import',
    ]);
    $authorize = function (string $url) use ($identityProvider, $user): string {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $parameters);
        $claims = $identityProvider->idTokenClaims([
            'sub' => 'userinfo-subject',
            'nonce' => $parameters['nonce'],
            'amr' => ['mfa'],
        ]);
        unset($claims['email'], $claims['email_verified']);
        $identityProvider->modifyTokenResponseUsing(function (array $response) use ($identityProvider, $claims): array {
            $response['id_token'] = $identityProvider->sign($claims);

            return $response;
        });

        return $identityProvider->authorize($url, ['sub' => 'userinfo-subject'], [
            'email' => $user->email,
            'email_verified' => true,
        ]);
    };

    if ($firstSignsIn) {
        $url = (string) $this->get(route('oidc.redirect'))->assertRedirect()->headers->get('Location');
        $this->get($authorize($url))->assertRedirect();
        $this->assertAuthenticatedAs($user);
        expect($link->refresh()->email_at_link)->toBe($user->email)
            ->and($link->email_verified_at_link)->toBeTrue();
    }

    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id]);
    $challenge = $this->postJson(route('permissions.store'), ['name' => 'can-review-content'])->assertStatus(423);
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $confirmation = $this->postJson(route('access.step-up.begin'), [
        'context' => $challenge->json('context'),
        'method' => 'identity_provider',
    ])->assertOk();
    $this->get($authorize($confirmation->json('redirect')))->assertOk();

    $this->postJson(route('identity-confirmation.result'), ['attempt' => $confirmation->json('attempt')])
        ->assertOk()->assertJsonStructure(['proof']);
})->with([true, false]);

it('finishes a provider confirmation while mandatory two-factor enrolment is pending', function () {
    $this->confirmSensitiveRequests(false);
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    app(SettingsRepositoryService::class)->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'two_factor_required', true);
    $user = User::factory()->create();
    UserIdentity::query()->create([
        'user_id' => $user->id,
        'issuer' => FAKE_ISSUER,
        'subject' => 'pending-enrolment-subject',
        'link_method' => 'legacy_import',
        'email_at_link' => $user->email,
        'email_verified_at_link' => true,
    ]);
    $authorize = function (string $url) use ($identityProvider, $user): string {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $parameters);

        return $identityProvider->authorize($url, [
            'sub' => 'pending-enrolment-subject',
            'nonce' => $parameters['nonce'],
            'amr' => ['mfa'],
            'email' => $user->email,
            'email_verified' => true,
        ]);
    };
    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id]);
    $payload = [
        'current_password' => 'password',
        'password' => 'harbour clouds over the bay',
        'password_confirmation' => 'harbour clouds over the bay',
    ];
    $challenge = $this->putJson(route('user-password.update'), $payload)->assertStatus(423);
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());

    // Without a pending confirmation in this session, the callback stays behind the enrolment gate.
    $this->get(route('oidc.callback', ['state' => str_repeat('a', 64), 'code' => 'unused']))
        ->assertRedirect(route('security.edit'));

    $confirmation = $this->postJson(route('access.step-up.begin'), [
        'context' => $challenge->json('context'),
        'method' => 'identity_provider',
    ])->assertOk();
    $this->get($authorize($confirmation->json('redirect')))->assertOk();
    $proof = $this->postJson(route('identity-confirmation.result'), ['attempt' => $confirmation->json('attempt')])
        ->assertOk()->json('proof');

    $this->putJson(route('user-password.update'), $payload, ['X-Identity-Confirmation' => $proof])->assertRedirect();
    expect(Hash::check('harbour clouds over the bay', $user->refresh()->password))->toBeTrue();
});

it('does not automatically relink a changed address after mailbox proof', function (bool $viaReset) {
    config(['session.serialization' => 'json']);
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => true]);
    $user = User::factory()->create();
    $user->update(['email' => 'new-mailbox@example.com']);

    expect($user->markEmailAsVerified())->toBeTrue();
    if ($viaReset) {
        $this->post(route('password.update'), [
            'email' => $user->email,
            'token' => Password::broker()->createToken($user),
            'password' => 'new-mailbox-password',
            'password_confirmation' => 'new-mailbox-password',
        ])->assertSessionHasNoErrors();
    }

    signInThroughSso($this, $identityProvider, [
        'sub' => 'new-subject',
        'email' => $user->email,
        'email_verified' => true,
    ])->assertRedirect(route('login'));
    $this->assertGuest();
    expect($user->ssoIdentities()->exists())->toBeFalse();
})->with([true, false]);

it('relinks from confirmed settings using a freshly read JSON session', function () {
    config(['session.driver' => 'database', 'session.serialization' => 'json']);
    $this->confirmSensitiveRequests(false);
    Cache::put('health-badge', ['status' => 'ok', 'label' => 'OK'], now()->addHour());
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => false]);
    $user = User::factory()->create();
    $user->update(['email' => 'changed@example.com']);
    expect($user->markEmailAsVerified())->toBeTrue();
    $this->actingAs($user)->withSession([
        Auth::guard('web')->getName() => $user->id,
        EnsureActiveBrowserUserMiddleware::SESSION_VERSION_KEY => $user->getRawOriginal('browser_session_version'),
        'auth.password_confirmed_at' => now()->getTimestamp(),
    ]);
    $start = $this->post(route('sso-link.start'))->assertRedirect();
    $url = (string) $start->headers->get('Location');
    $cookie = $start->getCookie(config()->string('session.cookie'), false);
    $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    app('auth')->forgetGuards();
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');

    $this->get($identityProvider->authorize($url, [
        'sub' => 'settings-subject',
        'email' => $user->email,
        'email_verified' => true,
    ]))->assertRedirect(route('security.edit'))->assertSessionHasNoErrors();
    expect($user->ssoIdentities()->sole()->subject)->toBe('settings-subject');
    $this->assertAuthenticatedAs($user);
});

it('lets an operator relink in SSO-only mode after mailbox recovery', function () {
    config(['session.serialization' => 'json']);
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => false, 'oidc_only' => true]);
    expect(app(SsoOnlyModeService::class)->isActive())->toBeTrue();
    $user = User::factory()->create();
    $user->update(['email' => 'changed@example.com']);

    $this->artisan('externa:relink-sso', ['email' => $user->email, 'subject' => 'new-subject'])->assertFailed();
    expect($user->markEmailAsVerified())->toBeTrue();
    $this->post(route('password.update'), [
        'email' => $user->email,
        'token' => Password::broker()->createToken($user),
        'password' => 'new-mailbox-password',
        'password_confirmation' => 'new-mailbox-password',
    ])->assertSessionHasNoErrors();
    $apiKey = ApiKey::factory()->create(['owner_id' => $user->id]);
    $this->artisan('externa:relink-sso', ['email' => $user->email, 'subject' => 'new-subject'])->assertSuccessful();
    expect($apiKey->fresh()->revoked_at)->not->toBeNull();
    $this->artisan('externa:relink-sso', ['email' => $user->email, 'subject' => 'different-subject'])->assertFailed();

    signInThroughSso($this, $identityProvider, [
        'sub' => 'new-subject',
        'email' => $user->email,
        'email_verified' => true,
    ])->assertRedirect();
    $this->assertAuthenticatedAs($user);
});

it('preserves the fallback TOTP through verified mailbox recovery until an operator relinks', function () {
    config(['session.serialization' => 'json']);
    enableOidc(['oidc_only' => true]);
    $user = User::factory()->withTwoFactor()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $secret = $user->two_factor_secret;
    $user->update(['email' => 'new-breakglass@example.com']);
    expect($user->markEmailAsVerified())->toBeTrue();

    $this->post(route('password.update'), [
        'email' => $user->email,
        'token' => Password::broker()->createToken($user),
        'password' => 'new-mailbox-password',
        'password_confirmation' => 'new-mailbox-password',
    ])->assertSessionHasNoErrors();

    expect($user->refresh()->two_factor_secret)->toBe($secret)
        ->and($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->is_email_change_pending)->toBeFalse();

    $this->artisan('externa:relink-sso', ['email' => $user->email, 'subject' => 'recovered-admin'])->assertSuccessful();
    expect($user->ssoIdentities()->sole()->subject)->toBe('recovered-admin');
});

it('keeps password break-glass protected by its original TOTP after signed mailbox verification', function () {
    config(['session.serialization' => 'json']);
    enableOidc(['oidc_only' => true]);
    $user = User::factory()->withTwoFactor()->create();
    $user->assignRole(RoleEnum::SuperAdmin->value);
    $secret = $user->two_factor_secret;
    $user->update(['email' => 'new-breakglass@example.com']);
    expect($user->markEmailAsVerified())->toBeTrue();

    expect($user->refresh()->two_factor_secret)->toBe($secret)
        ->and($user->is_email_change_pending)->toBeFalse();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    expect(session('login.id'))->toBe($user->id);
    $this->assertGuest();
});

it('refuses a stored SSO link bound to a different local address', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    $user = User::factory()->create();
    linkIdentity($user, 'stored-subject')->update(['email_at_link' => 'previous@example.com']);

    signInThroughSso($this, $identityProvider, ['sub' => 'stored-subject'])->assertRedirect(route('login'));

    $this->assertGuest();
});

it('links an account stored before the users standard whatever the case of either email', function () {
    // Users standard: the model stores the email lower-cased, laravel-oidc matches the lower-cased claim.
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    $user = User::factory()->create(['email' => ' SSO.Mixed@Example.COM ']);

    enableOidc(['oidc_auto_link' => true]);
    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-mixed-case',
        'email' => 'Sso.Mixed@example.com',
        'email_verified' => true,
    ])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect($user->refresh()->email)->toBe('sso.mixed@example.com')
        ->and(User::query()->count())->toBe(1);
});

it('signs a legacy mixed-case account in through SSO after the email migration', function () {
    // Externa 1.5 stored the address as typed; the upgrade normalises it, SSO links it.
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    $legacyUserId = (int) DB::table('users')->insertGetId([
        ...User::factory()->make()->getAttributes(),
        'public_id' => (string) Str::uuid7(),
        'email' => ' SSO.Legacy@Example.COM',
        'created_at' => now('UTC'),
        'updated_at' => now('UTC'),
    ]);
    app(UserEmailNormalisationService::class)->normalise();

    enableOidc(['oidc_auto_link' => true]);
    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-legacy-case',
        'email' => 'sso.legacy@example.com',
        'email_verified' => true,
    ])->assertRedirect();

    $this->assertAuthenticatedAs(User::query()->findOrFail($legacyUserId));
});

it('jit on creates user with default role and allowed domain', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc([
        'oidc_jit_provisioning' => true,
        'allowed_domains' => ['example.com'],
        'default_user_role' => 'member',
    ]);

    Role::query()->firstOrCreate([
        'name' => 'member',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ], [
        'is_assignable' => true,
    ]);
    Role::query()->where('name', 'member')->update(['is_assignable' => true]);

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-jit',
        'email' => 'sso@example.com',
        'email_verified' => true,
        'given_name' => 'Sso',
        'family_name' => 'User',
    ])->assertRedirect();

    $user = User::query()->where('email', 'sso@example.com')->first();
    expect($user)->not->toBeNull()
        ->and($user->password)->toBeNull()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->hasRole('member'))->toBeTrue()
        ->and(UserIdentity::query()->where('user_id', $user->id)->where('subject', 'sub-jit')->exists())->toBeTrue();

    $this->assertAuthenticatedAs($user);
});

it('rejects inactive users', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    $user = User::factory()->create(['is_active' => false]);
    linkIdentity($user, 'sub-inactive');

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-inactive'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('treats subjects as case-sensitive', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    $upper = User::factory()->create(['email' => 'upper@example.com']);
    $lower = User::factory()->create(['email' => 'lower@example.com']);
    linkIdentity($upper, 'Sub-Case');
    linkIdentity($lower, 'sub-case');

    signInThroughSso($this, $identityProvider, ['sub' => 'Sub-Case', 'email' => 'nobody@example.com'])
        ->assertRedirect();
    $this->assertAuthenticatedAs($upper);
    $this->post(route('logout'));

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-case', 'email' => 'nobody@example.com'])
        ->assertRedirect();
    $this->assertAuthenticatedAs($lower);
});

it('keeps a break-glass local admin while SSO-only hides the password form', function () {
    enableOidc(['oidc_only' => true]);
    $breakGlass = User::factory()->withTwoFactor()->create([
        'email' => 'breakglass@example.com',
    ]);
    $breakGlass->assignRole(RoleEnum::SuperAdmin->value);

    $regular = User::factory()->create([
        'email' => 'regular@example.com',
    ]);

    $this->get(route('login'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('canUseOidc', true)
        ->where('isPasswordLoginVisible', false));

    $this->get(route('login', ['local' => 1]))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('isPasswordLoginVisible', true));

    $this->post(route('login.store'), [
        'email' => 'regular@example.com',
        'password' => 'password',
    ])->assertSessionHasErrors();
    $this->assertGuest();

    $this->post(route('login.store'), [
        'email' => 'breakglass@example.com',
        'password' => 'password',
    ]);
    // Confirmed 2FA: Fortify may challenge; either authenticated or redirected to 2FA is fine
    // as long as the credentials were accepted for the break-glass account.
    expect(session('login.id') === $breakGlass->id || auth()->id() === $breakGlass->id)->toBeTrue();
});

it('project settings encrypt oidc secret and never return plaintext', function () {
    $user = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($user)
        ->put(route('project.security.update'), baseSecurityPayload([
            'oidc_enabled' => true,
            'oidc_issuer' => 'https://idp.example.com/realms/externa',
            'oidc_client_id' => 'externa-app',
            'oidc_client_secret' => 'plain-secret-value',
            'oidc_button_label' => 'SSO',
            'oidc_jit_provisioning' => false,
            'oidc_auto_link' => false,
            'oidc_only' => false,
        ]))
        ->assertSessionHasNoErrors();

    $project = app(ProjectSettingsService::class);
    expect($project->security()->oidcClientSecret())->toBe('plain-secret-value')
        ->and($project->security()->isOidcLoginAvailable())->toBeTrue();

    $this->actingAs($user)
        ->get(route('project.security.edit'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('project.oidc_client_secret_configured', true)
            ->missing('project.oidc_client_secret')
            ->where('oidcCallbackUrl', url('/auth/oidc/callback'))
            ->where('oidcBackchannelLogoutUrl', url('/auth/oidc/backchannel-logout'))
        );
});

it('does not bridge a case-variant oidc_sub onto the victim (MySQL/MariaDB collation)', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc(['oidc_auto_link' => false]);
    rememberLegacyImportIssuer();
    $victim = User::factory()->create([
        'email' => 'victim@example.com',
        'oidc_sub' => 'Sub-Case',
    ]);

    signInThroughSso($this, $identityProvider, [
        'sub' => 'sub-case',
        'email' => 'attacker@example.com',
        'email_verified' => true,
    ])->assertRedirect(route('login'));

    $this->assertGuest();
    expect(UserIdentity::query()->count())->toBe(0)
        ->and($victim->fresh()->oidc_sub)->toBe('Sub-Case');
});

it('bridges only when the token issuer equals the persisted import issuer', function () {
    enableOidc(['oidc_auto_link' => false]);
    rememberLegacyImportIssuer(FAKE_ISSUER);
    $user = User::factory()->create(['oidc_sub' => 'sub-legacy']);

    $foreignIdentity = new AuthenticatedIdentityData(
        issuer: 'https://other-idp.example.com',
        subject: 'sub-legacy',
        claims: ['sub' => 'sub-legacy', 'email' => 'legacy@example.com'],
        idToken: 'unused',
        accessToken: 'unused',
        sessionId: null,
    );

    app(LegacyOidcSubjectBridgeService::class)->promoteIfNeeded($foreignIdentity);

    expect(UserIdentity::query()->count())->toBe(0)
        ->and($user->fresh()->oidc_sub)->toBe('sub-legacy');
});

it('does not bridge under a new IdP after Settings switch even when the login issuer matches Settings', function () {
    enableOidc(['oidc_auto_link' => false, 'oidc_issuer' => 'https://new-idp.example.com']);
    rememberLegacyImportIssuer('https://old-idp.example.com');
    $user = User::factory()->create(['oidc_sub' => 'sub-from-old-idp']);

    $newIdpIdentity = new AuthenticatedIdentityData(
        issuer: 'https://new-idp.example.com',
        subject: 'sub-from-old-idp',
        claims: ['sub' => 'sub-from-old-idp', 'email' => 'legacy@example.com'],
        idToken: 'unused',
        accessToken: 'unused',
        sessionId: null,
    );

    app(LegacyOidcSubjectBridgeService::class)->promoteIfNeeded($newIdpIdentity);

    expect(UserIdentity::query()->count())->toBe(0)
        ->and($user->fresh()->oidc_sub)->toBe('sub-from-old-idp');
});

it('swallows a unique-index race when promoting a legacy subject', function () {
    enableOidc();
    rememberLegacyImportIssuer();
    User::factory()->create(['oidc_sub' => 'sub-race', 'email' => 'race@example.com']);

    // Throw the unique-index exception without a real DB conflict: PostgreSQL would abort the
    // RefreshDatabase transaction on a real duplicate, and later assertions would fail.
    UserIdentity::creating(function (): void {
        throw new UniqueConstraintViolationException(
            'testing',
            'insert into user_identities',
            [],
            new RuntimeException('duplicate key'),
        );
    });

    $identity = new AuthenticatedIdentityData(
        issuer: FAKE_ISSUER,
        subject: 'sub-race',
        claims: ['sub' => 'sub-race', 'email' => 'race@example.com', 'email_verified' => true],
        idToken: 'unused',
        accessToken: 'unused',
        sessionId: null,
    );

    app(LegacyOidcSubjectBridgeService::class)->promoteIfNeeded($identity);

    expect(UserIdentity::query()->where('subject', 'sub-race')->count())->toBe(0);
});

it('throttles the OIDC redirect at 60/min per IP and leaves the callback alone', function () {
    Http::preventStrayRequests();
    FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();

    for ($attempt = 0; $attempt < 60; $attempt++) {
        $this->get(route('oidc.redirect'))->assertRedirect();
    }

    $this->get(route('oidc.redirect'))->assertStatus(429);

    $this->get(route('oidc.callback', ['state' => 'missing', 'code' => 'missing']))
        ->assertRedirect(route('login'))
        ->assertStatus(302);
});

it('blocks registration while SSO-only is on', function () {
    $this->skipUnlessFortifyFeature(Features::registration());

    enableOidc(['oidc_only' => true]);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'registration_enabled' => true,
    ]);
    app(ProjectSettingsService::class)->forgetRawCache();

    $this->get(route('register'))->assertForbidden();

    $this->post(route('register.store'), [
        'first_name' => 'New',
        'last_name' => 'User',
        'email' => 'new@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasErrors('email');

    expect(User::query()->where('email', 'new@example.com')->exists())->toBeFalse();
});

it('refuses password break-glass for a passkey-only super-admin under SSO-only', function () {
    $this->skipUnlessFortifyFeature(Features::passkeys());

    enableOidc(['oidc_only' => true]);
    $passkeyOnly = User::factory()->create([
        'email' => 'passkey-admin@example.com',
        'two_factor_secret' => null,
        'two_factor_confirmed_at' => null,
    ]);
    $passkeyOnly->assignRole(RoleEnum::SuperAdmin->value);
    $passkeyOnly->passkeys()->create([
        'name' => 'Laptop',
        'credential_id' => 'cred-'.uniqid(),
        'credential' => ['publicKeyCredentialId' => 'cred', 'aaguid' => '00000000-0000-0000-0000-000000000000'],
    ]);

    expect($passkeyOnly->hasPasskeysEnabled())->toBeTrue()
        ->and($passkeyOnly->hasEnabledTwoFactorAuthentication())->toBeFalse();

    $this->post(route('login.store'), [
        'email' => 'passkey-admin@example.com',
        'password' => 'password',
    ])->assertSessionHasErrors();

    $this->assertGuest();
});

it('refuses to enable SSO-only without an active break-glass super-admin', function () {
    FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    $user = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($user)
        ->put(route('project.security.update'), baseSecurityPayload([
            'oidc_enabled' => true,
            'oidc_issuer' => FAKE_ISSUER,
            'oidc_client_id' => 'externa-app',
            'oidc_client_secret' => 'plain-secret-value',
            'oidc_only' => true,
        ]))
        ->assertSessionHasErrors('oidc_only');

    expect(app(ProjectSettingsService::class)->security()->isOidcOnlyEnabled())->toBeFalse();

    $breakGlass = User::factory()->withTwoFactor()->create();
    $breakGlass->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($user)
        ->put(route('project.security.update'), baseSecurityPayload([
            'oidc_enabled' => true,
            'oidc_issuer' => FAKE_ISSUER,
            'oidc_client_id' => 'externa-app',
            'oidc_client_secret' => 'plain-secret-value',
            'oidc_only' => true,
        ]))
        ->assertSessionHasNoErrors();

    expect(app(ProjectSettingsService::class)->security()->isOidcOnlyEnabled())->toBeTrue();
});

it('turns SSO-only on only while the issuer answers, and stays editable during an outage', function () {
    FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    $owner = User::factory()->withTwoFactor()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $save = fn (array $overrides = []) => $this->actingAs($owner)->put(route('project.security.update'), baseSecurityPayload([
        'oidc_enabled' => true,
        'oidc_issuer' => FAKE_ISSUER,
        'oidc_client_id' => 'externa-app',
        'oidc_client_secret' => 'plain-secret-value',
        'oidc_only' => true,
        ...$overrides,
    ]));

    foreach (['https://down.example.com', 'http://127.0.0.1:8765'] as $deadIssuer) {
        $save(['oidc_issuer' => $deadIssuer])->assertSessionHasErrors('oidc_issuer');
    }

    expect(app(ProjectSettingsService::class)->security()->isOidcOnlyEnabled())->toBeFalse();

    $save()->assertSessionHasNoErrors();
    expect(app(ProjectSettingsService::class)->security()->isOidcOnlyEnabled())->toBeTrue();

    Http::swap(new HttpFactory);
    Http::fake(['*' => Http::response(status: 503)]);

    $save(['login_max_attempts' => 7])->assertSessionHasNoErrors();
    $save(['oidc_issuer' => 'https://other.example.com'])->assertSessionHasErrors('oidc_issuer');
});

it('keeps password login when SSO-only is saved but SSO is disabled', function () {
    enableOidc([
        'oidc_enabled' => false,
        'oidc_only' => true,
    ]);

    $regular = User::factory()->create([
        'email' => 'password-user@example.com',
    ]);

    $this->get(route('login'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('canUseOidc', false)
        ->where('isPasswordLoginVisible', true));

    $this->post(route('login.store'), [
        'email' => 'password-user@example.com',
        'password' => 'password',
    ])->assertRedirect();

    $this->assertAuthenticatedAs($regular);
});

it('sets no remember-me cookie on an SSO login, so a back-channel logout ends the session', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    $user = User::factory()->create();
    linkIdentity($user, 'sub-remember');

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-remember', 'sid' => 'idp-session'])
        ->assertRedirect()
        ->assertCookieMissing(Auth::guard('web')->getRecallerName());
    $this->assertAuthenticatedAs($user);

    $this->post('/auth/oidc/backchannel-logout', [
        'logout_token' => $identityProvider->sign($identityProvider->logoutTokenClaims(['sub' => 'sub-remember', 'sid' => 'idp-session']), ['typ' => 'logout+jwt']),
    ])->assertOk();

    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('logs out a local user with a normal redirect', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('logout'))
        ->assertRedirect('/');

    $this->assertGuest();
});

it('clears same-origin history before sending an Inertia logout to the provider', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    $user = User::factory()->create(['email' => 'sso-logout@example.com']);
    linkIdentity($user, 'sub-logout');

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-logout'])->assertRedirect();
    $this->assertAuthenticatedAs($user);

    $response = $this->withHeaders([
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
    ])->post(route('logout'));

    $this->assertGuest();
    $response->assertStatus(409)->assertHeader('X-Inertia-Location', route('oidc.logout.prepare'));
    $resetPage = $this->flushHeaders()->get(route('oidc.logout.prepare'))->assertOk();
    expect($resetPage->inertiaPage())->toHaveKey('component', 'auth/oidc-logout')->toHaveKey('clearHistory', true);
    expect(json_encode($resetPage->inertiaPage()))->not->toContain('id_token_hint');

    $exit = $this->get(route('oidc.logout.continue'))->assertRedirect();
    expect((string) $exit->headers->get('Location'))->toStartWith(FAKE_ISSUER.'/protocol/openid-connect/logout?')
        ->toContain('id_token_hint=')
        ->toContain('post_logout_redirect_uri=');

    $this->get(route('oidc.logout.continue'))->assertRedirect('/');
});

it('returns from the IdP logout through the state check to the login page', function () {
    Log::spy();
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    linkIdentity(User::factory()->create(), 'sub-logout-return');
    signInThroughSso($this, $identityProvider, ['sub' => 'sub-logout-return'])->assertRedirect();

    $response = $this->post(route('logout'))->assertRedirect(route('oidc.logout.prepare'));
    $exit = $this->get(route('oidc.logout.continue'))->assertRedirect();
    parse_str((string) parse_url((string) $exit->headers->get('Location'), PHP_URL_QUERY), $parameters);
    $stateCookie = $response->getCookie('oidc_logout_state');

    expect($parameters['post_logout_redirect_uri'] ?? null)->toBe(url('/auth/oidc/logged-out'))
        ->and($parameters['state'] ?? '')->not->toBe('')
        ->and($stateCookie)->not->toBeNull();

    $this->withCookie('oidc_logout_state', (string) $stateCookie?->getValue())
        ->get(route('oidc.logged-out', ['state' => $parameters['state']]))
        ->assertRedirect(route('login'))
        ->assertCookieExpired('oidc_logout_state');

    Log::shouldNotHaveReceived('warning', fn (string $message): bool => str_contains($message, 'post-logout return'));
});

it('uses the same-origin reset for a non-Inertia SSO logout', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    $user = User::factory()->create(['email' => 'sso-logout-plain@example.com']);
    linkIdentity($user, 'sub-logout-plain');

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-logout-plain'])->assertRedirect();
    $this->assertAuthenticatedAs($user);

    $this->post(route('logout'))->assertRedirect(route('oidc.logout.prepare'));

    $this->assertGuest();
    expect($this->get(route('oidc.logout.prepare'))->assertOk()->inertiaPage())->toHaveKey('component', 'auth/oidc-logout');
    $response = $this->get(route('oidc.logout.continue'))->assertRedirect();
    expect((string) $response->headers->get('Location'))
        ->toStartWith(FAKE_ISSUER.'/protocol/openid-connect/logout?');
});

it('falls back to the local logout redirect when the IdP has no end-session endpoint', function () {
    $identityProvider = FakeIdentityProvider::fake(issuer: FAKE_ISSUER, clientId: 'externa-app');
    enableOidc();
    $user = User::factory()->create(['email' => 'sso-no-end-session@example.com']);
    linkIdentity($user, 'sub-no-end-session');

    signInThroughSso($this, $identityProvider, ['sub' => 'sub-no-end-session'])->assertRedirect();
    $this->assertAuthenticatedAs($user);

    $identityProvider->withDiscovery(['end_session_endpoint' => null]);
    cache()->flush();

    $response = $this->withHeaders([
        'X-Inertia' => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
    ])->post(route('logout'));

    $this->assertGuest();
    $response->assertStatus(409);
    expect($response->headers->get('X-Inertia-Location'))->toEndWith('/');
});

it('refuses to disable the last break-glass admin 2FA while SSO-only is active', function () {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());

    enableOidc(['oidc_only' => true]);
    $secret = (new Google2FA)->generateSecretKey();
    $breakGlass = User::factory()->withTwoFactor()->create([
        'email' => 'last-breakglass@example.com',
        'two_factor_secret' => encrypt($secret),
    ]);
    $breakGlass->assignRole(RoleEnum::SuperAdmin->value);

    // Turning the authenticator off needs the password plus a code, not the password alone.
    $this->confirmSensitiveRequests(false);
    $this->actingAs($breakGlass)->withSession([Auth::guard('web')->getName() => $breakGlass->id, 'auth.password_confirmed_at' => time()]);
    $challenge = $this->deleteJson(route('two-factor.disable'))->assertStatus(423);
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $challenge->json('context'), 'method' => 'password_and_totp'])
        ->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), [
        'attempt' => $attempt, 'password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($secret),
    ])->assertOk()->json('proof');

    $this->delete(route('two-factor.disable'), [], ['X-Identity-Confirmation' => $proof])
        ->assertSessionHasErrors('email');

    expect($breakGlass->fresh()->hasEnabledTwoFactorAuthentication())->toBeTrue();
});

it('keeps the only passkey break-glass sign-in available during account recovery', function (string $operation) {
    enableOidc(['oidc_only' => true]);
    $administrator = User::factory()->unverified()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $passkey = $administrator->passkeys()->create([
        'name' => 'Recovery passkey',
        'credential_id' => 'last-break-glass-passkey',
        'credential' => ['publicKeyCredentialId' => 'last-break-glass-passkey'],
    ]);
    $password = $administrator->password;

    if ($operation === 'reset') {
        $this->post(route('password.update'), [
            'token' => Password::broker()->createToken($administrator),
            'email' => $administrator->email,
            'password' => 'harbour-lantern-copper',
            'password_confirmation' => 'harbour-lantern-copper',
        ])->assertSessionHasErrors('email');
    } else {
        $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
            'id' => $administrator->id,
            'hash' => sha1($administrator->email),
        ]);
        $this->actingAs($administrator)->get($link)->assertSessionHasErrors('email');
    }

    expect($administrator->refresh()->canSignInWithPasskey())->toBeTrue()
        ->and($administrator->password)->toBe($password)
        ->and($administrator->hasVerifiedEmail())->toBeFalse()
        ->and($passkey->fresh())->not->toBeNull();
})->with(['reset', 'verification']);

it('keeps the only break-glass factors when a self-service email change would clear them', function (string $surface) {
    enableOidc(['oidc_only' => true]);
    $this->withoutMiddleware(RequireSensitiveIdentityMiddleware::class);
    $administrator = User::factory()->withTwoFactor()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $email = $administrator->email;

    $this->actingAs($administrator)->call(
        $surface === 'profile' ? 'PATCH' : 'PUT',
        $surface === 'profile' ? route('profile.update') : route('users.update', $administrator),
        [
            'first_name' => $administrator->first_name,
            'email' => 'updated@example.test',
            'locale' => 'en',
            'timezone' => 'UTC',
        ],
    )->assertSessionHasErrors('email');

    expect($administrator->refresh()->email)->toBe($email)
        ->and($administrator->hasVerifiedEmail())->toBeTrue()
        ->and($administrator->hasEnabledTwoFactorAuthentication())->toBeTrue();
})->with(['profile', 'user administration']);

it('refuses operator recovery that would clear the only break-glass TOTP', function () {
    enableOidc(['oidc_only' => true]);
    $administrator = User::factory()->unverified()->withTwoFactor()->create()->assignRole(RoleEnum::SuperAdmin->value);

    $this->artisan('externa:verify-user-email', ['email' => $administrator->email, '--force' => true])
        ->expectsOutput('SSO-only mode needs an active super-admin with confirmed two-factor authentication or a passkey.')
        ->assertFailed();

    expect($administrator->refresh()->hasVerifiedEmail())->toBeFalse()
        ->and($administrator->hasEnabledTwoFactorAuthentication())->toBeTrue();
});

it('keeps the only TOTP break-glass sign-in available after email verification', function () {
    enableOidc(['oidc_only' => true]);
    $administrator = User::factory()->unverified()->withTwoFactor()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(10), [
        'id' => $administrator->id,
        'hash' => sha1($administrator->email),
    ]);

    $this->actingAs($administrator)->get($link)->assertSessionHasNoErrors();

    expect($administrator->refresh()->hasVerifiedEmail())->toBeTrue()
        ->and($administrator->hasEnabledTwoFactorAuthentication())->toBeTrue()
        ->and(app(OidcBreakGlassPolicyService::class)->isBreakGlassAccount($administrator))->toBeTrue();
});

it('refuses to strip the last break-glass admin role while SSO-only is active', function () {
    enableOidc(['oidc_only' => true]);
    $breakGlass = User::factory()->withTwoFactor()->create();
    $breakGlass->assignRole(RoleEnum::SuperAdmin->value);

    $readerRole = Role::query()->where('name', RoleEnum::Reader->value)->firstOrFail();

    $this->actingAs($breakGlass)
        ->put(route('users.update', $breakGlass), [
            'role_ids' => [$readerRole->id],
        ])
        ->assertSessionHasErrors('role_ids');

    expect($breakGlass->fresh()->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
});

it('keeps the last break-glass admin active and in its role although another super-admin exists', function (string $surface) {
    enableOidc(['oidc_only' => true]);
    config()->set('ai.tools.destructive_enabled', true);
    $breakGlass = User::factory()->withTwoFactor()->create()->assignRole(RoleEnum::SuperAdmin->value);
    // A super-admin too, but without a second factor, so not a break-glass account.
    $other = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    // SSO-only mode lets nobody else confirm the form with a password.
    $this->actingAs($surface === 'form' ? $breakGlass : $other);

    if ($surface === 'form') {
        $this->put(route('users.update', $breakGlass), ['is_active' => false])->assertSessionHasErrors('is_active');
        $this->put(route('users.update', $breakGlass), ['role_ids' => []])->assertSessionHasErrors('role_ids');
    } else {
        foreach ([['is_active' => false], ['role_names_json' => '[]']] as $change) {
            expect((string) (new ManageUsers)->handle(new Request(['action' => 'update', 'user_id' => $breakGlass->id, ...$change])))->toStartWith('Error:');
        }
    }

    expect($breakGlass->refresh()->is_active)->toBeTrue()->and($breakGlass->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
})->with(['form', 'assistant']);

it('refuses to delete the last break-glass admin while SSO-only is active', function () {
    enableOidc(['oidc_only' => true]);
    $first = User::factory()->withTwoFactor()->create();
    $first->assignRole(RoleEnum::SuperAdmin->value);
    $last = User::factory()->withTwoFactor()->create();
    $last->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($last)
        ->delete(route('users.destroy', $first))
        ->assertRedirect(route('users.index'));

    expect($first->fresh()->trashed())->toBeTrue();

    $this->actingAs($last)
        ->from(route('users.index'))
        ->delete(route('users.destroy', $last))
        ->assertSessionHasErrors('is_active');

    expect($last->fresh()->trashed())->toBeFalse();
});

it('refuses bulk delete of the last break-glass admin while SSO-only is active', function () {
    enableOidc(['oidc_only' => true]);
    $breakGlass = User::factory()->withTwoFactor()->create();
    $breakGlass->assignRole(RoleEnum::SuperAdmin->value);
    $bystander = User::factory()->create();

    $this->actingAs($breakGlass)
        ->from(route('users.index'))
        ->post(route('users.bulk-actions'), [
            'action' => 'delete',
            'ids' => [$breakGlass->id, $bystander->id],
        ])
        ->assertSessionHasErrors('ids');

    expect($breakGlass->fresh()->trashed())->toBeFalse()
        ->and($bystander->fresh()->trashed())->toBeFalse();
});

it('applies the self-service email rules to AI ManageUsers', function (bool $hasOtherBreakGlass) {
    config(['ai.tools.destructive_enabled' => true]);
    enableOidc(['oidc_only' => true]);
    $administrator = User::factory()->withTwoFactor()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $email = $administrator->email;
    $secret = $administrator->two_factor_secret;
    $recoveryCodes = $administrator->two_factor_recovery_codes;
    $passkey = $administrator->passkeys()->create([
        'name' => 'Administrator key',
        'credential_id' => 'ai-email-change-key',
        'credential' => ['publicKeyCredentialId' => 'ai-email-change-key'],
    ]);

    if ($hasOtherBreakGlass) {
        User::factory()->withTwoFactor()->create()->assignRole(RoleEnum::SuperAdmin->value);
    }

    $this->actingAs($administrator);
    $result = (string) (new ManageUsers)->handle(new Request([
        'action' => 'update',
        'user_id' => $administrator->id,
        'email' => 'updated@example.test',
    ]));

    $administrator->refresh();

    if ($hasOtherBreakGlass) {
        expect($result)->toContain('"ok": true')
            ->and($administrator->email)->toBe('updated@example.test')
            ->and($administrator->hasVerifiedEmail())->toBeFalse()
            ->and($administrator->two_factor_secret)->toBeNull()
            ->and($administrator->two_factor_confirmed_at)->toBeNull()
            ->and($administrator->two_factor_recovery_codes)->toBeNull()
            ->and($passkey->fresh())->toBeNull();
    } else {
        expect($result)->toStartWith('Error: SSO-only mode needs an active super-admin')
            ->and($administrator->email)->toBe($email)
            ->and($administrator->hasVerifiedEmail())->toBeTrue()
            ->and($administrator->hasEnabledTwoFactorAuthentication())->toBeTrue()
            ->and($administrator->two_factor_secret)->toBe($secret)
            ->and($administrator->two_factor_recovery_codes)->toBe($recoveryCodes)
            ->and($passkey->fresh())->not->toBeNull();
    }
})->with(['another break-glass admin' => true, 'only break-glass admin' => false]);

it('refuses AI ManageUsers delete of the last break-glass admin while SSO-only is active', function () {
    config(['ai.tools.destructive_enabled' => true]);
    enableOidc(['oidc_only' => true]);
    $actor = User::factory()->create();
    $actor->assignRole(RoleEnum::SuperAdmin->value);
    $breakGlass = User::factory()->withTwoFactor()->create();
    $breakGlass->assignRole(RoleEnum::SuperAdmin->value);

    $this->actingAs($actor);

    $result = (string) (new ManageUsers)->handle(new Request([
        'action' => 'delete',
        'user_id' => $breakGlass->id,
    ]));

    expect($result)->toContain('Error:')
        ->and($result)->toContain('SSO-only mode needs an active super-admin')
        ->and($breakGlass->fresh()->trashed())->toBeFalse();
});

it('prunes logout revocations also while SSO is switched off, so expired identifiers do not stay', function (): void {
    $prune = collect(app(Schedule::class)->events())
        ->first(fn (Event $event): bool => str_contains((string) $event->command, 'oidc:prune-logout-revocations'));

    enableOidc(['oidc_enabled' => false]);
    app()->forgetScopedInstances();
    app(ProjectSettingsService::class)->forgetRawCache();
    expect($prune->filtersPass(app()))->toBeTrue();
});

it('exposes the provider client secret only through clientSecret after laravel-oidc rc13', function (): void {
    if (config('app.key') === null || config('app.key') === '') {
        Config::set('app.key', 'base64:'.base64_encode(str_repeat('x', 32)));
    }

    enableOidc();

    expect(app(ProviderConfigurationRepositoryContract::class))->toBeInstanceOf(OidcSettingsRepositoryService::class);

    $configuration = app(ProviderConfigurationRepositoryContract::class)->configuration();

    expect($configuration->clientSecret())->toBe('fake-client-secret')
        ->and(fn (): string => serialize($configuration))->toThrow(LogicException::class);
});
