<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Auth\SsoRelinkingService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

it('rolls back account changes and key revocation when recovery audit cannot be saved', function (string $path): void {
    Notification::fake();
    $user = User::factory()->withTwoFactor()->create($path === 'operator verification' ? [
        'email_verified_at' => null, 'email_ownership_verified_at' => null,
    ] : []);
    $key = ApiKey::factory()->create(['owner_id' => $user->id]);
    $passkey = null;
    if ($path === 'automatic SSO link') {
        $user->forceFill(['is_password_set_by_email_reset' => true])->save();
        $passkey = $user->passkeys()->create([
            'name' => 'Earlier key',
            'credential_id' => 'earlier-rollback-test-key',
            'credential' => ['publicKeyCredentialId' => 'earlier-rollback-test-key'],
        ]);
        $passkey->forceFill(['is_pending_sso_link_revocation' => true])->save();
    }

    $before = $user->fresh();
    $this->withoutExceptionHandling();

    if ($path === 'administrator password') {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $this->actingAs(User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value));
        $this->confirmSensitiveRequests();
    }

    Activity::creating(static fn (Activity $activity): ?bool => $activity->event === 'account_recovered' ? false : null);

    expect(fn () => match ($path) {
        'emailed reset' => $this->post(route('password.update'), [
            'token' => Password::broker()->createToken($user),
            'email' => $user->email,
            'password' => 'recovery-password-for-test',
            'password_confirmation' => 'recovery-password-for-test',
        ]),
        'administrator password' => $this->put(route('users.update', $user), [
            'first_name' => $user->first_name,
            'email' => $user->email,
            'password' => 'recovery-password-for-test',
        ]),
        'operator factors' => Artisan::call('externa:reset-factors', [
            'email' => $user->email, '--reason' => 'Verified', '--operator' => 'Incident record', '--force' => true,
        ]),
        'operator verification' => Artisan::call('externa:verify-user-email', [
            'email' => $user->email, '--force' => true,
        ]),
        'operator SSO link' => app(SsoRelinkingService::class)->linkByAdministrator($user, 'https://idp.example.test', 'operator-subject'),
        'automatic SSO link' => DB::transaction(fn () => $user->ssoIdentities()->create([
            'issuer' => 'https://idp.example.test',
            'subject' => 'automatic-subject',
            'email_at_link' => $user->email,
            'email_verified_at_link' => true,
            'link_method' => 'auto_link_email',
        ])),
    })->toThrow(RuntimeException::class, 'The activity log did not record the account recovery.');

    $user->refresh();
    expect($user->password)->toBe($before->password)
        ->and($user->two_factor_secret)->toBe($before->two_factor_secret)
        ->and($user->getRawOriginal('email_verified_at'))->toBe($before->getRawOriginal('email_verified_at'))
        ->and($user->getRawOriginal('browser_session_version'))->toBe($before->getRawOriginal('browser_session_version'))
        ->and($key->fresh()->revoked_at)->toBeNull()
        ->and($user->ssoIdentities()->exists())->toBeFalse();
    if ($passkey !== null) {
        expect($passkey->fresh())->not->toBeNull();
    }

    $this->assertDatabaseMissing('activity_log', ['event' => 'api_key_revoked', 'subject_id' => $key->id]);
    Notification::assertNothingSent();
})->with(['emailed reset', 'administrator password', 'operator factors', 'operator verification', 'operator SSO link', 'automatic SSO link']);
