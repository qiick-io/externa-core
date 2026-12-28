<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Events\PasskeyVerified;
use Laravel\Passkeys\Passkey;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\Enums\StepUpMethodEnum;
use Tests\Support\StepUpLockoutFixture;

it('restores password confirmation only after a successful password sign-in', function (): void {
    $user = User::factory()->create();
    $lockout = new StepUpLockoutFixture($user);
    $readFailures = fn (): array => [
        $lockout->failures(StepUpMethodEnum::Password), $lockout->failures(StepUpMethodEnum::Totp),
    ];
    $lockout->lock(StepUpMethodEnum::Password);
    $lockout->lock(StepUpMethodEnum::Totp);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong-password']);
    $this->assertGuest();
    expect($readFailures())->toBe([StepUpLockoutFixture::FAILURES, StepUpLockoutFixture::FAILURES]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    expect($readFailures())->toBe([null, StepUpLockoutFixture::FAILURES]);
});

it('restores TOTP confirmation after verifying a newly enrolled authenticator', function (): void {
    $user = User::factory()->create();
    $lockout = new StepUpLockoutFixture($user);
    $lockout->lock(StepUpMethodEnum::Totp);

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->post(route('two-factor.enable'))->assertRedirect();
    expect($lockout->failures(StepUpMethodEnum::Totp))->toBe(StepUpLockoutFixture::FAILURES);

    $secret = decrypt($user->refresh()->two_factor_secret);
    $this->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])->assertRedirect();

    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull();
    expect($lockout->failures(StepUpMethodEnum::Totp))->toBeNull();
});

it('restores only the factors verified in a completed two-factor sign-in', function (bool $usesRecoveryCode): void {
    $secret = (new Google2FA)->generateSecretKey();
    $user = User::factory()->create([
        'two_factor_secret' => encrypt($secret),
        'two_factor_recovery_codes' => encrypt(json_encode(['saved-recovery-code'])),
        'two_factor_confirmed_at' => now(),
    ]);
    $lockout = new StepUpLockoutFixture($user);
    $readFailures = fn (): array => [
        $lockout->failures(StepUpMethodEnum::Password),
        $lockout->failures(StepUpMethodEnum::Totp),
        $lockout->failures(StepUpMethodEnum::RecoveryCode),
    ];
    $lockout->lock(StepUpMethodEnum::Password);
    $lockout->lock(StepUpMethodEnum::Totp);
    $lockout->lock(StepUpMethodEnum::RecoveryCode);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
    expect($readFailures())->toBe(array_fill(0, 3, StepUpLockoutFixture::FAILURES));

    $this->postJson(route('two-factor.login.store'), ['code' => 'invalid'])->assertUnprocessable();
    $this->assertGuest();
    expect($readFailures())->toBe(array_fill(0, 3, StepUpLockoutFixture::FAILURES));

    $credential = $usesRecoveryCode ? ['recovery_code' => 'saved-recovery-code'] : ['code' => (new Google2FA)->getCurrentOtp($secret)];
    $this->postJson(route('two-factor.login.store'), $credential)->assertNoContent();
    $this->assertAuthenticatedAs($user);
    expect($readFailures())->toBe($usesRecoveryCode
        ? [null, StepUpLockoutFixture::FAILURES, null]
        : [null, null, StepUpLockoutFixture::FAILURES]);
})->with(['authenticator code' => false, 'saved recovery code' => true]);

it('restores just the verified passkey when sign-in completes', function (): void {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create([
        'name' => 'Laptop',
        'credential_id' => Base64UrlSafe::encodeUnpadded('laptop-key'),
        'credential' => ['transports' => ['internal']],
    ]);
    $passkey->setRelation('user', $user);
    $lockout = new StepUpLockoutFixture($user);
    $otherCredential = 'other-key';
    $readFailures = fn (): array => [
        $lockout->failures(StepUpMethodEnum::Passkey, $passkey->credential_id),
        $lockout->failures(StepUpMethodEnum::Passkey, $otherCredential),
    ];
    $lockout->lock(StepUpMethodEnum::Passkey, $passkey->credential_id);
    $lockout->lock(StepUpMethodEnum::Passkey, $otherCredential);
    $this->mock(VerifyPasskey::class)->shouldReceive('__invoke')->once()
        ->andReturnUsing(function () use ($user, $passkey, $readFailures): Passkey {
            PasskeyVerified::dispatch($user, $passkey);
            expect($readFailures())->toBe([StepUpLockoutFixture::FAILURES, StepUpLockoutFixture::FAILURES]);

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
    expect($readFailures())->toBe([null, StepUpLockoutFixture::FAILURES]);
});
