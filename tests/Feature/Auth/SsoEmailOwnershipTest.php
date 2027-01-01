<?php

declare(strict_types=1);

use App\Ai\Tools\ManageUsers;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Laravel\Ai\Tools\Request;
use Qiick\Oidc\Models\UserIdentity;

function linkSsoEmailOwnershipFixture(
    User $user,
    string $issuer = 'https://idp.example.com',
    ?string $emailAtLink = null,
    string $subject = 'linked-subject',
): UserIdentity {
    return UserIdentity::query()->create([
        'user_id' => $user->id,
        'issuer' => $issuer,
        'subject' => $subject,
        'email_at_link' => $emailAtLink ?? $user->email,
    ]);
}

test('email changes clear the legacy subject and nonmatching issuer links', function () {
    $user = User::factory()->create([
        'oidc_sub' => 'previous-subject',
        'is_sso_auto_link_allowed' => true,
    ]);
    linkSsoEmailOwnershipFixture($user);
    $retained = linkSsoEmailOwnershipFixture($user, 'https://secondary.example.com', 'updated@example.com');
    $unasserted = linkSsoEmailOwnershipFixture($user, 'https://unasserted.example.com');
    $unasserted->forceFill(['email_at_link' => null])->save();

    $user->update(['email' => 'updated@example.com']);

    expect($user->refresh()->oidc_sub)->toBeNull()
        ->and($user->is_sso_auto_link_allowed)->toBeFalse()
        ->and($user->hasVerifiedEmail())->toBeFalse()
        ->and($user->ssoIdentities()->pluck('id')->all())->toBe([$retained->id]);
});

test('a reset without a pending change removes mismatched SSO links and preserves separate email verification', function () {
    $user = User::factory()->create(['oidc_sub' => 'legacy-subject']);
    linkSsoEmailOwnershipFixture($user, emailAtLink: 'previous@example.com', subject: 'legacy-subject');
    $retained = linkSsoEmailOwnershipFixture($user, 'https://secondary.example.com');
    $unasserted = linkSsoEmailOwnershipFixture($user, 'https://unasserted.example.com');
    $unasserted->forceFill(['email_at_link' => null])->save();

    $this->post(route('password.update'), [
        'email' => $user->email,
        'token' => Password::broker()->createToken($user),
        'password' => 'different-password',
        'password_confirmation' => 'different-password',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    expect($user->refresh()->oidc_sub)->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->ssoIdentities()->orderBy('id')->pluck('id')->all())->toBe([$retained->id, $unasserted->id]);
});

test('signed verification removes SSO identities linked before mailbox proof', function () {
    $user = User::factory()->unverified()->create(['oidc_sub' => 'legacy-subject']);
    linkSsoEmailOwnershipFixture($user, emailAtLink: 'previous@example.com', subject: 'legacy-subject');
    $retained = linkSsoEmailOwnershipFixture($user, 'https://secondary.example.com');

    $url = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]);
    $this->actingAs($user)->get($url)->assertRedirect();

    expect($user->refresh()->oidc_sub)->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->ssoIdentities()->pluck('id')->all())->toBe([$retained->id]);
});

test('profile updates revoke SSO links only when the email changes', function () {
    $this->confirmSensitiveRequests();
    $user = User::factory()->create();
    linkSsoEmailOwnershipFixture($user);
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->unix()]);

    $this->patch(route('profile.update'), [
        'first_name' => 'Updated',
        'last_name' => $user->last_name,
        'locale' => $user->locale,
        'timezone' => $user->timezone,
        'email' => $user->email,
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));
    expect(UserIdentity::query()->where('user_id', $user->id)->exists())->toBeTrue();

    $this->patch(route('profile.update'), [
        'first_name' => 'Updated',
        'last_name' => $user->last_name,
        'locale' => $user->locale,
        'timezone' => $user->timezone,
        'email' => 'profile-updated@example.com',
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));
    expect(UserIdentity::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('administrator email changes revoke SSO links', function () {
    $this->confirmSensitiveRequests();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $administrator = User::factory()->create();
    $administrator->assignRole(RoleEnum::SuperAdmin->value);
    $user = User::factory()->create();
    linkSsoEmailOwnershipFixture($user);

    $this->actingAs($administrator)
        ->withSession(['auth.password_confirmed_at' => now()->unix()])
        ->put(route('users.update', $user), ['email' => 'admin-updated@example.com'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('users.index'));

    expect(UserIdentity::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and($user->refresh()->hasVerifiedEmail())->toBeFalse();
});

test('the user management tool revokes SSO links on an email change', function () {
    config(['ai.tools.destructive_enabled' => true]);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $administrator = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanEditUsers->value]);
    $administrator->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($administrator);
    $user = User::factory()->create();
    linkSsoEmailOwnershipFixture($user);

    $result = (string) (new ManageUsers)->handle(new Request([
        'action' => 'update',
        'user_id' => $user->id,
        'email' => 'tool-updated@example.com',
    ]));

    expect($result)->toContain('"ok": true')
        ->and(UserIdentity::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

test('mailbox proof removes factors enrolled on either side of an unproved address change', function (bool $viaReset, bool $isAuthenticatorAfterChange, bool $isAuthenticatorConfirmed) {
    config(['session.serialization' => 'json']);
    $this->freezeTime();
    $user = User::factory()->create();
    $previous = $user->passkeys()->create([
        'name' => 'Previous',
        'credential_id' => 'previous-passkey',
        'credential' => ['publicKeyCredentialId' => 'previous-passkey'],
    ]);
    $authenticator = [
        'two_factor_secret' => encrypt('pending-totp'),
        'two_factor_recovery_codes' => encrypt('["pending-code"]'),
        'two_factor_confirmed_at' => $isAuthenticatorConfirmed ? now() : null,
    ];
    if (! $isAuthenticatorAfterChange) {
        $user->forceFill($authenticator)->save();
    }

    $user->update(['email' => 'changed-mailbox@example.com']);
    $pending = $user->passkeys()->create([
        'name' => 'Pending',
        'credential_id' => 'pending-passkey',
        'credential' => ['publicKeyCredentialId' => 'pending-passkey'],
    ]);
    if ($isAuthenticatorAfterChange) {
        $user->forceFill($authenticator)->save();
    }

    if ($viaReset) {
        $this->post(route('password.update'), [
            'email' => $user->email,
            'token' => Password::broker()->createToken($user),
            'password' => 'new-mailbox-password',
            'password_confirmation' => 'new-mailbox-password',
        ])->assertSessionHasErrors('email');
        expect($user->refresh()->hasVerifiedEmail())->toBeFalse();
    }

    expect($user->markEmailAsVerified())->toBeTrue();

    expect($user->refresh()->is_email_change_pending)->toBeFalse()
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($previous->fresh())->toBeNull()
        ->and($pending->fresh())->toBeNull()
        ->and($user->refresh()->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull();
})->with([
    'reset requires verification that removes confirmed enrollment before change' => [true, false, true],
    'reset requires verification that removes unconfirmed enrollment before change' => [true, false, false],
    'reset requires verification that removes confirmed enrollment after change' => [true, true, true],
    'reset requires verification that removes unconfirmed enrollment after change' => [true, true, false],
    'verification removes enrollment after change' => [false, true, true],
]);

test('a later password reset preserves factors enrolled after mailbox proof', function () {
    $user = User::factory()->create();
    $user->update(['email' => 'proved-mailbox@example.com']);
    expect($user->markEmailAsVerified())->toBeTrue();
    $passkey = $user->passkeys()->create([
        'name' => 'After proof',
        'credential_id' => 'proved-passkey',
        'credential' => ['publicKeyCredentialId' => 'proved-passkey'],
    ]);
    $user->forceFill(['two_factor_secret' => encrypt('proved-totp')])->save();

    $this->post(route('password.update'), [
        'email' => $user->email,
        'token' => Password::broker()->createToken($user),
        'password' => 'another-mailbox-password',
        'password_confirmation' => 'another-mailbox-password',
    ])->assertSessionHasNoErrors();

    expect($passkey->fresh())->not->toBeNull()
        ->and(decrypt($user->refresh()->two_factor_secret))->toBe('proved-totp');
});

test('password reset preserves TOTP and passkeys without a pending email change', function (bool $isVerified) {
    config(['session.serialization' => 'json']);
    $user = User::factory()->withTwoFactor()->create([
        'email_verified_at' => $isVerified ? now() : null,
        'email_ownership_verified_at' => $isVerified ? now() : null,
        'is_sso_auto_link_allowed' => true,
    ]);
    $passkey = $user->passkeys()->create([
        'name' => 'Stable device',
        'credential_id' => 'stable-passkey',
        'credential' => ['publicKeyCredentialId' => 'stable-passkey'],
    ]);
    $secret = $user->two_factor_secret;
    $recovery = $user->two_factor_recovery_codes;

    $response = $this->post(route('password.update'), [
        'email' => $user->email,
        'token' => Password::broker()->createToken($user),
        'password' => 'changed-account-password',
        'password_confirmation' => 'changed-account-password',
    ]);

    if ($isVerified) {
        $response->assertSessionHasNoErrors();
    } else {
        $response->assertSessionHasErrors('email');
    }

    expect($passkey->fresh())->not->toBeNull()
        ->and($user->refresh()->two_factor_secret)->toBe($secret)
        ->and($user->two_factor_recovery_codes)->toBe($recovery);
})->with([true, false]);
