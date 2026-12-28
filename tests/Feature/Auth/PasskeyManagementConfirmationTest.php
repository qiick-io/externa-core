<?php

declare(strict_types=1);

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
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
    $this->confirmWithCode = fn () => $this->post(route('two-factor-confirmation.store'), [
        'password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($this->secret),
    ]);
});

it('removes a passkey only after the password and a code', function (): void {
    $this->delete(route('passkey.destroy', $this->passkey))->assertRedirect(route('two-factor-confirmation.show'));
    expect(Passkey::query()->whereKey($this->passkey->id)->exists())->toBeTrue();

    ($this->confirmWithCode)();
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
    $this->getJson(route('passkey.registration-options'))->assertStatus(423);

    ($this->confirmWithCode)();
    $this->getJson(route('passkey.registration-options'))->assertOk();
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

it('asks a passkey holder without an authenticator for the passkey, and adding an authenticator too', function (): void {
    $this->user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();

    $this->post(route('two-factor.enable'))->assertRedirect(route('two-factor-confirmation.show'));
    $this->get(route('two-factor-confirmation.show'))
        ->assertInertia(fn (Assert $page) => $page->component('auth/confirm-password')->where('isPasskeyOnly', true));
    $this->post(route('two-factor-confirmation.store'), ['password' => 'password', 'code' => '123456'])->assertSessionHasErrors('code');

    expect($this->user->fresh()->two_factor_secret)->toBeNull();
});
