<?php

declare(strict_types=1);

use App\Http\Middleware\RequireSensitiveIdentityMiddleware;
use App\Models\User;
use App\Services\Auth\SensitiveIdentityActionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use PragmaRX\Google2FA\Google2FA;

/*
 * Managing a confirmed authenticator needs a strong confirmation: a passkey or the password plus a code.
 */

beforeEach(function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());
    $this->secret = (new Google2FA)->generateSecretKey();
    $this->user = User::factory()->create([
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one', 'code-two'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->actingAs($this->user)->withSession([
        Auth::guard('web')->getName() => $this->user->id,
        'auth.password_confirmed_at' => now()->unix(),
    ]);
    $this->confirm = function (TestResponse $challenge, string $method, array $credentials): string {
        $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
        $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        $begin = $this->postJson(route('access.step-up.begin'), ['context' => $challenge->json('context'), 'method' => $method]);
        if (! $begin->isOk()) {
            return '';
        }

        return (string) $this->postJson(route('access.step-up.verify'), ['attempt' => $begin->json('attempt'), ...$credentials])->json('proof');
    };
});

it('refuses to manage a confirmed authenticator with a password confirmation alone', function (string $method, string $route): void {
    $challenge = $this->json($method, route($route))
        ->assertStatus(423)
        ->assertJsonPath('purpose', $route);

    expect(($this->confirm)($challenge, 'password', ['password' => 'password']))->toBe('');
    $user = $this->user->fresh();
    expect($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->recoveryCodes())->toBe(['code-one', 'code-two']);
})->with([
    'turn off' => ['DELETE', 'two-factor.disable'],
    'QR code' => ['GET', 'two-factor.qr-code'],
    'setup key' => ['GET', 'two-factor.secret-key'],
    'recovery codes' => ['GET', 'two-factor.recovery-codes'],
    'new recovery codes' => ['POST', 'two-factor.regenerate-recovery-codes'],
]);

it('turns the authenticator off after the password and a current code', function (): void {
    $challenge = $this->deleteJson(route('two-factor.disable'))->assertStatus(423);
    $proof = ($this->confirm)($challenge, 'password_and_totp', ['password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($this->secret)]);

    $this->deleteJson(route('two-factor.disable'), [], ['X-Identity-Confirmation' => $proof])->assertSuccessful();

    expect($this->user->fresh()->two_factor_secret)->toBeNull();
});

it('keeps enrolling a first authenticator possible with the password', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id, 'auth.password_confirmed_at' => now()->unix()]);

    $this->post(route('two-factor.enable'))->assertRedirect();
    $this->getJson(route('two-factor.qr-code'))->assertOk();
    $this->getJson(route('two-factor.secret-key'))->assertOk();

    $secret = decrypt($user->fresh()->two_factor_secret);
    $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect();

    // The code just entered proves the factor, so the new recovery codes show at once, but only those.
    $this->getJson(route('two-factor.recovery-codes'))->assertOk();
    $this->deleteJson(route('two-factor.disable'))->assertStatus(423);
});

it('refuses to replace or reconfirm a confirmed authenticator', function (): void {
    $before = $this->user->fresh()->two_factor_secret;

    $this->postJson(route('two-factor.enable'))->assertForbidden();
    $this->postJson(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($this->secret)])->assertForbidden();

    expect($this->user->fresh()->two_factor_secret)->toBe($before);
    // A repeated confirmation never opens the recovery codes of the existing authenticator.
    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
});

it('asks a passkey holder for a strong confirmation before adding an authenticator', function (): void {
    $this->user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    $this->user->passkeys()->create([
        'name' => 'Phone',
        'credential_id' => 'cred-totp-add-'.uniqid(),
        'credential' => ['publicKeyCredentialId' => 'cred-totp-add', 'aaguid' => '00000000-0000-0000-0000-000000000000'],
    ]);

    $challenge = $this->postJson(route('two-factor.enable'))->assertStatus(423);

    expect(($this->confirm)($challenge, 'password', ['password' => 'password']))->toBe('')
        ->and($this->user->fresh()->two_factor_secret)->toBeNull();
});

it('keeps a pending authenticator of a passkey holder to the session that started it', function (): void {
    $this->user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    $this->user->passkeys()->create([
        'name' => 'Phone',
        'credential_id' => 'cred-pending-'.uniqid(),
        'credential' => ['publicKeyCredentialId' => 'cred-pending', 'aaguid' => '00000000-0000-0000-0000-000000000000'],
    ]);
    // Stands in for the strong confirmation of the passkey, which a test cannot perform.
    $this->withoutMiddleware(RequireSensitiveIdentityMiddleware::class)->post(route('two-factor.enable'))->assertRedirect();
    $this->getJson(route('two-factor.qr-code'))->assertOk();
    $this->getJson(route('two-factor.secret-key'))->assertOk();

    // Another browser of the same person, with only a password confirmation, sees nothing of it.
    app('session.store')->forget(SensitiveIdentityActionService::PENDING_AUTHENTICATOR);
    $this->getJson(route('two-factor.qr-code'))->assertForbidden();
    $this->getJson(route('two-factor.secret-key'))->assertForbidden();
    $this->getJson(route('two-factor.recovery-codes'))->assertForbidden();
    $secret = decrypt($this->user->fresh()->two_factor_secret);
    $this->postJson(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertForbidden();
    // Nor can it cancel the setup or renew its recovery codes.
    $this->postJson(route('two-factor.regenerate-recovery-codes'))->assertForbidden();
    $this->deleteJson(route('two-factor.disable'))->assertForbidden();

    expect($this->user->fresh()->two_factor_confirmed_at)->toBeNull()
        ->and(decrypt($this->user->fresh()->two_factor_secret))->toBe($secret);
});
