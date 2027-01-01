<?php

declare(strict_types=1);

/**
 * Fourth #924 review regressions: step-up `auth_time` (S1) and no account switch (S2).
 */

use App\Enums\RoleEnum;
use App\Http\Middleware\RequireRecentAuthenticationMiddleware as M;
use App\Http\Middleware\ThrottleAuthSensitiveMiddleware;
use App\Models\User;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Tests\TestCase;

const STEP_UP_ISS = 'https://idp.example.com/realms/externa';

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->withoutVite();
    $this->withoutMiddleware(ThrottleAuthSensitiveMiddleware::class);
    $this->idp = FakeIdentityProvider::fake(issuer: STEP_UP_ISS, clientId: 'externa-app');
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'oidc_enabled' => true,
        'oidc_issuer' => STEP_UP_ISS,
        'oidc_client_id' => 'externa-app',
        'oidc_client_secret' => Crypt::encryptString('fake-client-secret'),
        'oidc_button_label' => 'SSO',
        'oidc_jit_provisioning' => true,
        'oidc_auto_link' => true,
        'oidc_only' => false,
    ]);
    $this->a = User::factory()->create(['password' => null, 'email' => 'a@example.com']);
    $this->b = User::factory()->create(['password' => null, 'email' => 'b@example.com']);
    UserIdentity::query()->create(['user_id' => $this->a->id, 'issuer' => STEP_UP_ISS, 'subject' => 'sub-a', 'email_at_link' => $this->a->email]);
    UserIdentity::query()->create(['user_id' => $this->b->id, 'issuer' => STEP_UP_ISS, 'subject' => 'sub-b', 'email_at_link' => $this->b->email]);
});

/**
 * @param  TestCase  $testCase
 */
function stepUpAuthorizationUrl($testCase): string
{
    $response = $testCase->get(route('oidc.step-up'));
    $response->assertRedirect();
    $location = (string) $response->headers->get('Location');
    expect($location)->toContain('prompt=login')->toContain('max_age=0');

    return $location;
}

test('control step-up with own subject stamps, keeps the same user and returns intended', function (): void {
    $this->actingAs($this->a)->get(route('sessions.index'))->assertRedirect(route('oidc.step-up'));
    $this->get($this->idp->authorize(stepUpAuthorizationUrl($this), ['sub' => 'sub-a']))
        ->assertRedirect(route('sessions.index'));
    $this->assertAuthenticatedAs($this->a);
    expect(session(M::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeInt()
        ->and(session('auth.password_confirmed_at'))->toBeNull();
    $this->get(route('sessions.index'))->assertOk();
});

test('an sso-only user can revoke other browsers after confirming with their provider', function (): void {
    DB::table('sessions')->insert([
        'id' => 'other-sso-session',
        'user_id' => $this->a->id,
        'payload' => '',
        'last_activity' => now()->unix(),
    ]);
    $this->actingAs($this->a)->withSession([
        Auth::guard('web')->getName() => $this->a->id,
        M::SSO_AUTHENTICATED_AT_SESSION_KEY => now()->unix(),
    ]);

    $destination = route('sessions.destroy-others');
    $challenge = $this->deleteJson($destination)->assertStatus(423);
    $this->assertDatabaseHas('sessions', ['id' => 'other-sso-session']);
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $challenge->json('context'),
        'method' => 'identity_provider',
    ])->assertOk()->assertJsonPath('methods', ['identity_provider']);
    $this->get($this->idp->authorize($attempt->json('redirect'), ['sub' => 'sub-a', 'amr' => ['mfa']]))->assertOk();
    $proof = $this->postJson(route('identity-confirmation.result'), ['attempt' => $attempt->json('attempt')])
        ->assertOk()->json('proof');

    $this->deleteJson($destination, headers: ['X-Identity-Confirmation' => $proof])
        ->assertRedirect(route('sessions.index'));
    $this->assertDatabaseMissing('sessions', ['id' => 'other-sso-session']);
    $this->assertAuthenticatedAs($this->a);
});

test('shared confirmation continues a passwordless administrators browser session', function (array $methods, string $tokenType, string $subject, bool $isAllowed): void {
    $this->idp->modifyTokenResponseUsing(fn (array $response): array => [...$response, 'token_type' => $tokenType]);
    $this->a->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($this->a)->withSession([Auth::guard('web')->getName() => $this->a->id]);
    $challenge = $this->getJson(route('activity-logs.export'))->assertStatus(423);
    $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
    $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());

    $attempt = $this->postJson(route('access.step-up.begin'), [
        'context' => $challenge->json('context'),
        'method' => 'identity_provider',
    ])->assertOk()->assertJsonPath('methods', ['identity_provider']);
    $this->get($this->idp->authorize($attempt->json('redirect'), ['sub' => $subject, 'amr' => $methods]))->assertOk();
    $result = $this->postJson(route('identity-confirmation.result'), ['attempt' => $attempt->json('attempt')]);
    if ($isAllowed) {
        $result->assertOk()->assertJsonPath('method', 'identity_provider')->assertJsonStructure(['proof']);
    } else {
        $result->assertUnprocessable()->assertJsonPath('code', 'step_up_verification_failed');
    }

    $this->getJson(route('activity-logs.export'))->assertStatus(423);
    if ($isAllowed) {
        $headers = ['X-Identity-Confirmation' => $result->json('proof')];
        $this->getJson(route('activity-logs.export', ['format' => 'csv']), $headers)->assertStatus(423);
        $this->getJson(route('activity-logs.export'), $headers)->assertOk();
        $this->getJson(route('activity-logs.export'), $headers)->assertStatus(423);
    }
})->with([
    'strong sign-in' => [['mfa'], 'bearer', 'sub-a', true],
    'password only' => [['pwd'], 'Bearer', 'sub-a', false],
    'another token type' => [['mfa'], 'DPoP', 'sub-a', false],
    'the linked account of another user' => [['mfa'], 'Bearer', 'sub-b', false],
]);

test('control step-up with another linked subject is refused, no switch, no stamp', function (): void {
    $this->actingAs($this->a);
    $this->get($this->idp->authorize(stepUpAuthorizationUrl($this), ['sub' => 'sub-b']))
        ->assertRedirect('/login');
    $this->assertAuthenticatedAs($this->a);
    expect(session(M::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
});

test('control step-up with an unlinked subject matching the email creates no link', function (): void {
    $this->actingAs($this->a);
    $this->get($this->idp->authorize(stepUpAuthorizationUrl($this), [
        'sub' => 'sub-new',
        'email' => 'a@example.com',
    ]))->assertRedirect('/login');
    $this->assertAuthenticatedAs($this->a);
    expect(UserIdentity::query()->where('subject', 'sub-new')->exists())->toBeFalse()
        ->and(User::query()->count())->toBe(2)
        ->and(session(M::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
});

test('control replaying the step-up callback url is refused', function (): void {
    $this->actingAs($this->a);
    $callback = $this->idp->authorize(stepUpAuthorizationUrl($this), ['sub' => 'sub-a']);
    $this->get($callback);
    session()->forget(M::SSO_AUTHENTICATED_AT_SESSION_KEY);
    $this->get($callback)->assertRedirect('/login');
    expect(session(M::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
    $this->assertAuthenticatedAs($this->a);
});

test('S1 step-up rejects an id_token whose auth_time predates the step-up', function (): void {
    $this->actingAs($this->a);
    $this->get($this->idp->authorize(stepUpAuthorizationUrl($this), [
        'sub' => 'sub-a',
        'auth_time' => time() - 86400,
    ]))->assertRedirect('/login');
    $this->assertAuthenticatedAs($this->a);
    expect(session(M::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
});

test('S1 step-up rejects an id_token without auth_time', function (): void {
    $this->actingAs($this->a);
    $this->get($this->idp->authorize(stepUpAuthorizationUrl($this), [
        'sub' => 'sub-a',
        'auth_time' => null,
    ]))->assertRedirect('/login');
    $this->assertAuthenticatedAs($this->a);
    expect(session(M::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
});

test('S2 a pending ordinary login while signed in does not switch the account', function (): void {
    $url = (string) $this->get(route('oidc.redirect'))->headers->get('Location');
    $this->actingAs($this->a);
    $this->get($this->idp->authorize($url, ['sub' => 'sub-b']))->assertRedirect('/');
    $this->assertAuthenticatedAs($this->a);
    expect(session(M::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeNull();
});

test('control ordinary sso login still works for a guest', function (): void {
    $url = (string) $this->get(route('oidc.redirect'))->headers->get('Location');
    $this->get($this->idp->authorize($url, ['sub' => 'sub-b']))->assertRedirect();
    $this->assertAuthenticatedAs($this->b);
    expect(session(M::SSO_AUTHENTICATED_AT_SESSION_KEY))->toBeInt();
});
