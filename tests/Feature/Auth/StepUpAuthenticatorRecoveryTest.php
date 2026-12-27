<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Passkey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\StepUp\StepUpStateService;
use Qiick\Access\StepUp\StepUpStoreService;

const STEP_UP_LOCKOUT_FAILURES = 100;

it('restores password confirmation only after a successful password sign-in', function (): void {
    $user = User::factory()->create();
    $state = app(StepUpStoreService::class);
    $readFailures = fn (): array => $state->write((string) $user->id, fn (StepUpStateService $state): array => [
        $state->get('factor:password'), $state->get('factor:totp'),
    ]);
    $state->write((string) $user->id, function (StepUpStateService $state): void {
        $state->put('factor:password', STEP_UP_LOCKOUT_FAILURES);
        $state->put('factor:totp', STEP_UP_LOCKOUT_FAILURES);
    });

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password']);
    $this->assertGuest();
    expect($readFailures())->toBe([STEP_UP_LOCKOUT_FAILURES, STEP_UP_LOCKOUT_FAILURES]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($readFailures())->toBe([null, STEP_UP_LOCKOUT_FAILURES]);
});

it('restores TOTP confirmation after verifying a newly enrolled authenticator', function (): void {
    $user = User::factory()->create();
    $state = app(StepUpStoreService::class);
    $readFailures = fn (): mixed => $state->write((string) $user->id, fn (StepUpStateService $state): mixed => $state->get('factor:totp'));
    $state->write((string) $user->id, fn (StepUpStateService $state) => $state->put('factor:totp', STEP_UP_LOCKOUT_FAILURES));

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('two-factor.enable'))->assertRedirect();
    expect($readFailures())->toBe(STEP_UP_LOCKOUT_FAILURES);

    $secret = decrypt($user->refresh()->two_factor_secret);
    $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect();

    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull();
    expect($readFailures())->toBeNull();
});

it('restores only the factors verified in a completed two-factor sign-in', function (bool $usesRecoveryCode): void {
    $secret = (new Google2FA)->generateSecretKey();
    $user = User::factory()->create([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['saved-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $state = app(StepUpStoreService::class);
    $readFailures = fn (): array => $state->write((string) $user->id, fn (StepUpStateService $state): array => [
        $state->get('factor:password'), $state->get('factor:totp'), $state->get('factor:recovery_code'),
    ]);
    $state->write((string) $user->id, function (StepUpStateService $state): void {
        $state->put('factor:password', STEP_UP_LOCKOUT_FAILURES);
        $state->put('factor:totp', STEP_UP_LOCKOUT_FAILURES);
        $state->put('factor:recovery_code', STEP_UP_LOCKOUT_FAILURES);
    });

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
    expect($readFailures())->toBe(array_fill(0, 3, STEP_UP_LOCKOUT_FAILURES));

    $this->postJson(route('two-factor.login.store'), ['code' => 'invalid'])->assertUnprocessable();
    $this->assertGuest();
    expect($readFailures())->toBe(array_fill(0, 3, STEP_UP_LOCKOUT_FAILURES));

    $credential = $usesRecoveryCode ? ['recovery_code' => 'saved-recovery-code'] : ['code' => (new Google2FA)->getCurrentOtp($secret)];
    $this->postJson(route('two-factor.login.store'), $credential)->assertNoContent();
    $this->assertAuthenticatedAs($user);
    expect($readFailures())->toBe($usesRecoveryCode
        ? [null, STEP_UP_LOCKOUT_FAILURES, null]
        : [null, null, STEP_UP_LOCKOUT_FAILURES]);
})->with(['authenticator code' => false, 'saved recovery code' => true]);

it('restores just the verified passkey when sign-in completes', function (): void {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Laptop',
        'credential_id' => Base64UrlSafe::encodeUnpadded('laptop-key'),
        'credential' => ['transports' => ['internal']],
    ]);
    $passkey->setRelation('user', $user);
    $verifiedCounter = 'factor:passkey:'.hash('sha256', $passkey->credential_id);
    $otherCounter = 'factor:passkey:'.hash('sha256', 'other-key');
    $state = app(StepUpStoreService::class);
    $readFailures = fn (): array => $state->write((string) $user->id, fn (StepUpStateService $state): array => [
        $state->get($verifiedCounter), $state->get($otherCounter),
    ]);
    $state->write((string) $user->id, function (StepUpStateService $state) use ($verifiedCounter, $otherCounter): void {
        $state->put($verifiedCounter, STEP_UP_LOCKOUT_FAILURES);
        $state->put($otherCounter, STEP_UP_LOCKOUT_FAILURES);
    });
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()
        ->andReturnUsing(function () use ($user, $passkey, $readFailures): Passkey {
            PasskeyVerified::dispatch($user, $passkey);
            expect($readFailures())->toBe([STEP_UP_LOCKOUT_FAILURES, STEP_UP_LOCKOUT_FAILURES]);

            return $passkey;
        });
    $challenge = $this->getJson(route('passkey.login-options'))->assertOk()->json('options.challenge');
    $this->postJson(route('passkey.login'), ['credential' => [
        'id' => $passkey->credential_id,
        'rawId' => $passkey->credential_id,
        'type' => 'public-key',
        'response' => [
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded(json_encode([
                'type' => 'webauthn.get',
                'challenge' => $challenge,
                'origin' => config('app.url'),
            ], JSON_THROW_ON_ERROR)),
            'authenticatorData' => Base64UrlSafe::encodeUnpadded(str_repeat("\0", 37)),
            'signature' => Base64UrlSafe::encodeUnpadded('fixture-signature'),
        ],
    ]])->assertOk();
    $this->assertAuthenticatedAs($user);
    expect($readFailures())->toBe([null, STEP_UP_LOCKOUT_FAILURES]);
});
