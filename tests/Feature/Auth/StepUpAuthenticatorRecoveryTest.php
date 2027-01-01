<?php

declare(strict_types=1);

use App\Actions\Auth\RedeemRecoveryCodeAction;
use App\Http\Middleware\EnsureActiveBrowserUserMiddleware;
use App\Models\ApiKey;
use App\Models\User;
use App\Notifications\AccountRecoveredNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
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
    Notification::fake();
    $key = ApiKey::factory()->create(['owner_id' => $user->id]);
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
    expect($key->fresh()->revoked_at)->toBeNull();
    expect($readFailures())->toBe(array_fill(0, 3, StepUpLockoutFixture::FAILURES));

    $credential = $usesRecoveryCode ? ['recovery_code' => 'saved-recovery-code'] : ['code' => (new Google2FA)->getCurrentOtp($secret)];
    $response = $this->postJson(route('two-factor.login.store'), $credential)->assertNoContent();
    $this->assertAuthenticatedAs($user);
    expect($key->fresh()->revoked_at !== null)->toBe($usesRecoveryCode);
    expect($key->fresh()->revoked_by)->toBe($usesRecoveryCode ? $user->id : null);
    if ($usesRecoveryCode) {
        Notification::assertSentOnDemand(AccountRecoveredNotification::class);
        $response->assertSessionHas(
            EnsureActiveBrowserUserMiddleware::SESSION_VERSION_KEY,
            $user->fresh()->getRawOriginal('browser_session_version'),
        );
    } else {
        Notification::assertNothingSent();
    }

    expect($readFailures())->toBe($usesRecoveryCode
        ? [null, StepUpLockoutFixture::FAILURES, null]
        : [null, null, StepUpLockoutFixture::FAILURES]);
})->with(['authenticator code' => false, 'saved recovery code' => true]);

it('rolls back code redemption, access revocation and its audit without notifying', function (): void {
    Notification::fake();
    $user = User::factory()->withTwoFactor()->create([
        'two_factor_recovery_codes' => encrypt(json_encode(['saved-recovery-code'])),
    ]);
    $key = ApiKey::factory()->create(['owner_id' => $user->id]);

    try {
        DB::transaction(function () use ($user, $key): void {
            app(RedeemRecoveryCodeAction::class)->execute($user, 'saved-recovery-code');
            expect($key->fresh()->revoked_at)->not->toBeNull();
            Notification::assertNothingSent();
            throw new RuntimeException('Roll back recovery');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Roll back recovery');
    }

    expect($user->fresh()->recoveryCodes())->toBe(['saved-recovery-code'])
        ->and($key->fresh()->revoked_at)->toBeNull();
    $this->assertDatabaseMissing('activity_log', ['event' => 'account_recovered', 'subject_id' => $user->id]);
    $this->assertDatabaseMissing('activity_log', ['event' => 'api_key_revoked', 'subject_id' => $key->id]);
    Notification::assertNothingSent();
});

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
