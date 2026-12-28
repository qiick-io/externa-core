<?php

declare(strict_types=1);

use App\Http\Middleware\RequireFactorConfirmationMiddleware;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Events\PasskeyVerified;
use PragmaRX\Google2FA\Google2FA;

/*
 * Managing a confirmed authenticator needs the authenticator (or a passkey) on top of the password.
 */

beforeEach(function (): void {
    $this->skipUnlessFortifyFeature(Features::twoFactorAuthentication());
    $this->secret = (new Google2FA)->generateSecretKey();
    $this->user = User::factory()->create([
        'two_factor_secret' => encrypt($this->secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one', 'code-two'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
});

it('refuses to manage a confirmed authenticator with a password confirmation alone', function (): void {
    $this->getJson(route('two-factor.qr-code'))->assertStatus(423);
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect(route('two-factor-confirmation.show'));
    $this->delete(route('two-factor.disable'))->assertRedirect(route('two-factor-confirmation.show'));

    $user = $this->user->fresh();
    expect($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->recoveryCodes())->toBe(['code-one', 'code-two']);
});

it('allows managing the authenticator after the password and a current code', function (): void {
    $this->delete(route('two-factor.disable'))->assertRedirect(route('two-factor-confirmation.show'));
    $this->post(route('two-factor-confirmation.store'), [
        'password' => 'password',
        'code' => (new Google2FA)->getCurrentOtp($this->secret),
    ])->assertRedirect(route('security.edit'));

    $this->getJson(route('two-factor.recovery-codes'))->assertOk()->assertExactJson(['code-one', 'code-two']);
    $this->delete(route('two-factor.disable'))->assertRedirect();

    expect($this->user->fresh()->two_factor_secret)->toBeNull();
});

it('rejects a wrong code or a wrong password', function (array $input): void {
    $code = (new Google2FA)->getCurrentOtp($this->secret);
    $this->post(route('two-factor-confirmation.store'), [...['password' => 'password', 'code' => $code], ...$input])
        ->assertSessionHasErrors();

    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
})->with([
    'wrong code' => [['code' => '000000']],
    'wrong password' => [['password' => 'not-the-password']],
]);

it('expires the factor confirmation after five minutes', function (): void {
    $this->post(route('two-factor-confirmation.store'), ['password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($this->secret)]);
    $this->getJson(route('two-factor.recovery-codes'))->assertOk();

    $this->travel(RequireFactorConfirmationMiddleware::MAX_AGE_SECONDS + 1)->seconds();

    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
});

it('keeps enrolling a first authenticator possible with the password', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    $this->post(route('two-factor.enable'))->assertRedirect();
    $this->getJson(route('two-factor.qr-code'))->assertOk();
    $this->getJson(route('two-factor.secret-key'))->assertOk();

    $secret = decrypt($user->fresh()->two_factor_secret);
    $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect();

    // The code just entered confirms the factor, so the new recovery codes show at once.
    $this->getJson(route('two-factor.recovery-codes'))->assertOk();
});

it('counts a passkey confirmation as the second factor, but not a passkey sign-in', function (string $route, bool $isConfirmed): void {
    $this->skipUnlessFortifyFeature(Features::passkeys());
    $passkey = $this->user->passkeys()->create([
        'name' => 'Phone',
        'credential_id' => 'cred-step-up-'.uniqid(),
        'credential' => ['publicKeyCredentialId' => 'cred-step-up', 'aaguid' => '00000000-0000-0000-0000-000000000000'],
    ]);
    $request = Request::create('/', 'POST');
    $request->setLaravelSession(app('session.store'));
    $request->setRouteResolver(fn () => Route::getRoutes()->getByName($route));
    app()->instance('request', $request);

    PasskeyVerified::dispatch($this->user, $passkey);

    expect(session()->has(RequireFactorConfirmationMiddleware::PROOF))->toBe($isConfirmed);
})->with([
    'confirmation' => ['passkey.confirm', true],
    'sign-in' => ['passkey.login', false],
]);

it('asks for the password and a code on the confirmation page', function (): void {
    $this->get(route('two-factor-confirmation.show'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/confirm-password')->where('requiresCode', true));
});

it('refuses to replace or reconfirm a confirmed authenticator', function (): void {
    $before = $this->user->fresh()->two_factor_secret;

    $this->post(route('two-factor.enable'))->assertForbidden();
    $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($this->secret)])->assertForbidden();

    expect($this->user->fresh()->two_factor_secret)->toBe($before);
    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
});

it('spends a confirmation on the one change it was given for', function (): void {
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect(route('two-factor-confirmation.show'));
    $this->post(route('two-factor-confirmation.store'), ['password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($this->secret)]);

    $this->delete(route('two-factor.disable'))->assertRedirect(route('two-factor-confirmation.show'));
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect();
    $this->post(route('two-factor.regenerate-recovery-codes'))->assertRedirect(route('two-factor-confirmation.show'));

    $user = $this->user->fresh();
    expect($user->two_factor_confirmed_at)->not->toBeNull()
        ->and($user->recoveryCodes())->not->toBe(['code-one', 'code-two']);
});

it('ends the confirmation when the factors change', function (): void {
    $this->post(route('two-factor-confirmation.store'), ['password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($this->secret)]);
    $this->getJson(route('two-factor.recovery-codes'))->assertOk();

    $this->user->forceFill(['two_factor_secret' => encrypt((new Google2FA)->generateSecretKey())])->save();

    $this->getJson(route('two-factor.recovery-codes'))->assertStatus(423);
});
