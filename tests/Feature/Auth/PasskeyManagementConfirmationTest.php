<?php

declare(strict_types=1);

use App\Http\Middleware\RequireFactorConfirmationMiddleware;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Passkey;
use PragmaRX\Google2FA\Google2FA;

/*
 * Removing a passkey or adding another factor needs an existing factor on top of the password.
 */

beforeEach(function (): void {
    $this->skipUnlessFortifyFeature(Features::passkeys());
    $this->secret = (new Google2FA)->generateSecretKey();
    $this->user = User::factory()->create([
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->passkey = $this->user->passkeys()->create([
        'name' => 'Phone',
        'credential_id' => bin2hex(random_bytes(16)),
        'credential' => ['publicKeyCredentialId' => 'cred-manage', 'aaguid' => '00000000-0000-0000-0000-000000000000'],
    ]);
    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
    $this->challengeOf = function (TestResponse $response): string {
        parse_str((string) parse_url((string) ($response->headers->get('Location') ?? $response->json('redirect')), PHP_URL_QUERY), $query);

        return (string) ($query['challenge'] ?? '');
    };
    $this->confirmWithCode = fn (TestResponse $challenge) => $this->post(route('two-factor-confirmation.store'), [
        'challenge' => ($this->challengeOf)($challenge), 'password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($this->secret),
    ]);
    // Stands in for the browser ceremony: Fortify's passkey confirmation fires PasskeyVerified on its route.
    $this->confirmWithPasskey = function (TestResponse $challenge): void {
        $request = Request::create('/', 'POST', ['challenge' => ($this->challengeOf)($challenge)]);
        $request->setLaravelSession(app('session.store'));
        $request->setRouteResolver(fn () => Route::getRoutes()->getByName('passkey.confirm'));
        app()->instance('request', $request);
        PasskeyVerified::dispatch($this->user, $this->passkey);
    };
});

it('removes a passkey only after the password and a code', function (): void {
    $challenge = $this->delete(route('passkey.destroy', $this->passkey))->assertRedirectContains(route('two-factor-confirmation.show'));
    expect(Passkey::query()->whereKey($this->passkey->id)->exists())->toBeTrue();
    $this->get(route('two-factor-confirmation.show', ['challenge' => ($this->challengeOf)($challenge)]))
        ->assertInertia(fn (Assert $page) => $page->where('operation', 'removePasskey')->where('passkeyName', 'Phone'));

    ($this->confirmWithCode)($challenge);
    $this->delete(route('passkey.destroy', $this->passkey))->assertRedirect();

    expect(Passkey::query()->whereKey($this->passkey->id)->exists())->toBeFalse();
});

it('refuses the passkey of another person without asking for a confirmation', function (): void {
    $other = User::factory()->create();
    $this->actingAs($other)->withSession(['auth.password_confirmed_at' => time()]);

    $this->delete(route('passkey.destroy', $this->passkey))->assertForbidden();
});

it('adds another passkey only within one confirmation', function (): void {
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertStatus(423);
    $challenge = $this->getJson(route('passkey.registration-options'))->assertStatus(423);

    ($this->confirmWithCode)($challenge);
    $this->getJson(route('passkey.registration-options'))->assertOk();
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertUnprocessable();
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertStatus(423);
});

it('keeps registering a first passkey possible with the password', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    $this->getJson(route('passkey.registration-options'))->assertOk();
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertUnprocessable();
});

it('asks a passkey holder without an authenticator for the passkey', function (): void {
    $this->user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

    $challenge = $this->post(route('two-factor.enable'))->assertRedirectContains(route('two-factor-confirmation.show'));
    $this->get(route('two-factor-confirmation.show', ['challenge' => ($this->challengeOf)($challenge)]))
        ->assertInertia(fn (Assert $page) => $page->component('auth/confirm-password')->where('isPasskeyOnly', true));
    ($this->confirmWithCode)($challenge)->assertSessionHasErrors('code');

    expect($this->user->fresh()->two_factor_secret)->toBeNull();
});

it('keeps a pending authenticator of a passkey holder to the session that started it', function (): void {
    $this->user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
    ($this->confirmWithPasskey)($this->post(route('two-factor.enable')));
    $this->post(route('two-factor.enable'))->assertRedirect();
    expect($this->user->fresh()->two_factor_secret)->not->toBeNull();
    $this->getJson(route('two-factor.qr-code'))->assertOk();
    $this->getJson(route('two-factor.secret-key'))->assertOk();

    // Another browser of the same person, with only a password confirmation, sees nothing of it.
    app('session.store')->forget(RequireFactorConfirmationMiddleware::PENDING_AUTHENTICATOR);
    $this->getJson(route('two-factor.qr-code'))->assertForbidden();
    $this->getJson(route('two-factor.secret-key'))->assertForbidden();
    $this->getJson(route('two-factor.recovery-codes'))->assertForbidden();
    $secret = decrypt($this->user->fresh()->two_factor_secret);
    $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertForbidden();
    // Nor can it cancel the setup or renew its recovery codes.
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertForbidden();
    $this->delete(route('two-factor.disable'))->assertForbidden();

    expect($this->user->fresh()->two_factor_confirmed_at)->toBeNull()
        ->and(decrypt($this->user->fresh()->two_factor_secret))->toBe($secret);
});
