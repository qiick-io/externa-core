<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkey;
use PragmaRX\Google2FA\Google2FA;

/*
 * Removing a passkey or adding another factor needs a strong confirmation: a passkey or the password plus a code.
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
    $this->strongProof = fn (TestResponse $challenge): string => ($this->confirm)($challenge, 'password_and_totp', [
        'password' => 'password', 'code' => (new Google2FA)->getCurrentOtp($this->secret),
    ]);
});

it('removes a passkey only after a strong confirmation', function (): void {
    $challenge = $this->deleteJson(route('passkey.destroy', $this->passkey))
        ->assertStatus(423)
        ->assertJsonPath('purpose', 'passkey.destroy');
    expect(($this->confirm)($challenge, 'password', ['password' => 'password']))->toBe('')
        ->and(Passkey::query()->whereKey($this->passkey->id)->exists())->toBeTrue();

    $proof = ($this->strongProof)($challenge);
    $this->deleteJson(route('passkey.destroy', $this->passkey), [], ['X-Identity-Confirmation' => $proof])->assertSuccessful();

    expect(Passkey::query()->whereKey($this->passkey->id)->exists())->toBeFalse();
});

it('adds another passkey only within one strong confirmation', function (): void {
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertStatus(423);
    $challenge = $this->getJson(route('passkey.registration-options'))->assertStatus(423);

    $proof = ($this->strongProof)($challenge);
    $this->getJson(route('passkey.registration-options'), ['X-Identity-Confirmation' => $proof])->assertOk();
    $confirmedSession = app('session.store')->all();

    // The confirmation covers the ceremony it started: new options need a new one, and one registration attempt.
    $this->getJson(route('passkey.registration-options'))->assertStatus(423);
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertUnprocessable();
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertStatus(423);

    // A copy of the confirmed session cannot spend the same ceremony again.
    app('session.store')->replace($confirmedSession);
    app('session.store')->save();
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertStatus(423);
});

it('keeps registering a first passkey possible with the password', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->withSession([Auth::guard('web')->getName() => $user->id, 'auth.password_confirmed_at' => now()->unix()]);

    $this->getJson(route('passkey.registration-options'))->assertOk();
    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertUnprocessable();
});

it('spends a passkey ceremony once, also where the default cache is local to each worker', function (): void {
    config(['cache.default' => 'array']);
    $proof = ($this->strongProof)($this->getJson(route('passkey.registration-options'))->assertStatus(423));
    $this->getJson(route('passkey.registration-options'), ['X-Identity-Confirmation' => $proof])->assertOk();
    $confirmedSession = app('session.store')->all();

    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertUnprocessable();
    // A copy of the confirmed session, sent to another worker that starts with an empty local cache.
    app('cache')->store('array')->flush();
    app('session.store')->replace($confirmedSession);
    app('session.store')->save();

    $this->postJson(route('passkey.store'), ['name' => 'Laptop'])->assertStatus(423);
});
