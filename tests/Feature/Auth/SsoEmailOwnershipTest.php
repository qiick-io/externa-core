<?php

declare(strict_types=1);

use App\Ai\Tools\ManageUsers;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Notifications\PreviousEmailNoticeNotification;
use App\Notifications\VerifyChangedEmailNotification;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\URL;
use Laravel\Ai\Tools\Request;
use Laravel\Passkeys\Passkey;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

test('a saved email change drops SSO credentials and verification', function () {
    $user = User::factory()->create([
        'oidc_sub' => 'previous-subject',
        'is_sso_auto_link_allowed' => true,
    ]);

    $user->update(['email' => 'updated@example.com']);

    expect($user->refresh()->oidc_sub)->toBeNull()
        ->and($user->is_sso_auto_link_allowed)->toBeFalse()
        ->and($user->hasVerifiedEmail())->toBeFalse();
});

test('a password reset clears a legacy SSO link and establishes the current address', function () {
    $user = User::factory()->create([
        'oidc_sub' => 'legacy-subject',
        'oidc_email_at_link' => 'former@example.com',
    ]);

    $this->post(route('password.update'), [
        'email' => $user->email,
        'token' => Password::broker()->createToken($user),
        'password' => 'different-password',
        'password_confirmation' => 'different-password',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));

    expect($user->refresh()->oidc_sub)->toBeNull()
        ->and($user->is_sso_auto_link_allowed)->toBeFalse();
});

test('signed mailbox verification clears a legacy SSO link and establishes the current address', function () {
    $user = User::factory()->unverified()->create([
        'oidc_sub' => 'legacy-subject',
        'oidc_email_at_link' => 'former@example.com',
    ]);

    $verificationUrl = URL::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]);

    $this->actingAs($user)->get($verificationUrl)->assertRedirect();

    expect($user->refresh()->oidc_sub)->toBeNull()
        ->and($user->is_sso_auto_link_allowed)->toBeFalse()
        ->and($user->hasVerifiedEmail())->toBeTrue();
});

test('profile changes drop SSO credentials while other profile changes preserve them', function () {
    $user = User::factory()->create(['oidc_sub' => 'profile-subject']);
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->unix()]);

    $this->patch(route('profile.update'), [
        'first_name' => 'Updated',
        'last_name' => $user->last_name,
        'email' => $user->email,
    ])->assertSessionHasNoErrors();

    expect($user->refresh()->oidc_sub)->toBe('profile-subject');

    $this->patch(route('profile.update'), [
        'first_name' => 'Updated',
        'last_name' => $user->last_name,
        'email' => 'profile-updated@example.com',
    ])->assertSessionHasNoErrors();

    expect($user->refresh()->oidc_sub)->toBeNull();
});

test('email changes in user administration drop SSO credentials', function () {
    $administrator = User::factory()->create();
    $administrator->assignRole(Role::findOrCreate(RoleEnum::SuperAdmin->value, 'web'));
    $user = User::factory()->create(['oidc_sub' => 'admin-subject']);

    $this->actingAs($administrator)
        ->withSession(['auth.password_confirmed_at' => now()->unix()])
        ->put(route('users.update', $user), ['email' => 'admin-updated@example.com'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('users.index'));

    expect($user->refresh()->oidc_sub)->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeFalse();
});

test('a stale model still revokes a link established before the email write', function () {
    $user = User::factory()->unverified()->create();
    $concurrent = $user->fresh();
    $concurrent->forceFill([
        'oidc_sub' => 'recent-subject',
        'is_sso_auto_link_allowed' => true,
        'email_verified_at' => now(),
    ])->save();

    $user->update(['email' => 'updated@example.com']);

    expect($user->refresh()->oidc_sub)->toBeNull()
        ->and($user->is_sso_auto_link_allowed)->toBeFalse()
        ->and($user->hasVerifiedEmail())->toBeFalse();
});

test('the user management tool revokes SSO credentials when it writes a different email', function () {
    Notification::fake();
    config(['ai.tools.destructive_enabled' => true]);
    $this->seed(PermissionSeeder::class);
    $administrator = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanEditUsers->value]);
    $administrator->assignRole(Role::findOrCreate(RoleEnum::SuperAdmin->value, 'web'));
    $user = User::factory()->create(['oidc_sub' => 'tool-subject']);
    $previousEmail = $user->email;
    $this->actingAs($administrator);

    $result = (string) (new ManageUsers)->handle(new Request([
        'action' => 'update',
        'user_id' => $user->id,
        'email' => 'tool-updated@example.com',
    ]));

    expect($result)->toContain('"ok": true')
        ->and($user->refresh()->oidc_sub)->toBeNull();
    Notification::assertSentOnDemand(PreviousEmailNoticeNotification::class,
        fn ($notice, $channels, $notifiable) => $notifiable->routeNotificationFor('mail') === $previousEmail);
    Notification::assertSentOnDemand(VerifyChangedEmailNotification::class,
        fn ($notice, $channels, $notifiable) => $notifiable->routeNotificationFor('mail') === $user->email);
});

test('an email change and a mailbox-proven reset preserve SSO for the asserted address', function () {
    $user = User::factory()->create([
        'oidc_sub' => 'current-subject',
        'oidc_email_at_link' => 'updated@example.com',
    ]);

    $user->update(['email' => 'updated@example.com']);
    expect($user->refresh()->oidc_sub)->toBe('current-subject');
    expect($user->markEmailAsVerified())->toBeTrue();

    resetPasswordFromCurrentMailbox($this, $user);

    expect($user->refresh()->oidc_sub)->toBe('current-subject')
        ->and($user->oidc_email_at_link)->toBe('updated@example.com');
});

test('a case-only email update preserves an established SSO link and mailbox verification', function () {
    $user = User::factory()->create(['email' => 'original@example.com', 'oidc_sub' => 'current-subject']);

    $user->update(['email' => 'Original@example.com']);

    expect($user->refresh()->oidc_sub)->toBe('current-subject')
        ->and($user->hasVerifiedEmail())->toBeTrue();
});

test('separate mailbox verification revokes passkeys and authenticator enrollment before and after the address change', function (bool $refreshAuthenticator, bool $isAuthenticatorConfirmed) {
    $this->freezeTime();
    $user = User::factory()->create();
    $user->forceFill([
        'two_factor_secret' => encrypt('old-authenticator'),
        'two_factor_recovery_codes' => encrypt('["previous-code"]'),
        'two_factor_confirmed_at' => $isAuthenticatorConfirmed ? now() : null,
    ])->save();
    $previousPasskey = enrollSsoEmailTestPasskey($user, 'previous-device');

    $user->update(['email' => 'updated@example.com']);
    $currentPasskey = enrollSsoEmailTestPasskey($user, 'current-device');
    if ($refreshAuthenticator) {
        $user->forceFill([
            'two_factor_secret' => encrypt('pending-authenticator'),
            'two_factor_recovery_codes' => encrypt('["pending-code"]'),
            'two_factor_confirmed_at' => $isAuthenticatorConfirmed ? now() : null,
        ])->save();
    }
    expect($user->markEmailAsVerified())->toBeTrue();

    expect($user->refresh()->is_email_change_pending)->toBeFalse()
        ->and($previousPasskey->fresh())->toBeNull()
        ->and($currentPasskey->fresh())->toBeNull()
        ->and($user->refresh()->two_factor_secret)->toBeNull()
        ->and($user->two_factor_recovery_codes)->toBeNull()
        ->and($user->two_factor_confirmed_at)->toBeNull();
})->with([
    'confirmed before change' => [false, true],
    'unconfirmed before change' => [false, false],
    'confirmed after change' => [true, true],
    'unconfirmed after change' => [true, false],
]);

test('a later reset keeps factors enrolled after the address was proven', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    $user->forceFill(['two_factor_secret' => encrypt('old-authenticator')])->save();
    $user->update(['email' => 'updated@example.com']);
    expect($user->markEmailAsVerified())->toBeTrue();
    $passkey = enrollSsoEmailTestPasskey($user, 'after-proof');
    $user->forceFill([
        'two_factor_secret' => encrypt('current-authenticator'),
        'two_factor_recovery_codes' => encrypt('["current-code"]'),
        'two_factor_confirmed_at' => now(),
    ])->save();

    resetPasswordFromCurrentMailbox($this, $user);

    expect($passkey->fresh())->not->toBeNull()
        ->and(decrypt($user->refresh()->two_factor_secret))->toBe('current-authenticator')
        ->and(decrypt($user->two_factor_recovery_codes))->toBe('["current-code"]')
        ->and($user->two_factor_confirmed_at)->not->toBeNull();
});

test('a verified pre-upgrade address change keeps factors on password reset', function () {
    $this->freezeTime();
    $user = User::factory()->create(['oidc_sub' => 'legacy-subject']);
    $user->forceFill([
        'two_factor_secret' => encrypt('old-authenticator'),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $previousPasskey = enrollSsoEmailTestPasskey($user, 'historic-device');
    $this->travel(1)->seconds();

    // A pre-upgrade activity record identifies the last change of mailbox.
    Activity::query()->create([
        'description' => 'updated',
        'event' => 'updated',
        'subject_type' => $user->getMorphClass(),
        'subject_id' => $user->id,
        'attribute_changes' => [
            'old' => ['email' => 'former@example.com'],
            'attributes' => ['email' => $user->email],
        ],
    ]);
    $this->travel(1)->seconds();
    $user->forceFill(['email_verified_at' => now()])->save();
    $currentPasskey = enrollSsoEmailTestPasskey($user, 'replacement-device');

    resetPasswordFromCurrentMailbox($this, $user);

    expect($previousPasskey->fresh())->not->toBeNull()
        ->and($currentPasskey->fresh())->not->toBeNull()
        ->and($user->refresh()->oidc_sub)->toBeNull()
        ->and($user->two_factor_secret)->not->toBeNull();
});

test('an administrator-created account with an unchanged email keeps two-factor credentials', function () {
    config(['session.serialization' => 'json']);
    $user = User::factory()->unverified()->create(['is_sso_auto_link_allowed' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt('administrator-totp'),
        'two_factor_recovery_codes' => encrypt('["original-code"]'),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $passkey = enrollSsoEmailTestPasskey($user, 'unchanged-device');

    expect($user->markEmailAsVerified())->toBeTrue();
    resetPasswordFromCurrentMailbox($this, $user);

    expect($passkey->fresh())->not->toBeNull()
        ->and(decrypt($user->refresh()->two_factor_secret))->toBe('administrator-totp')
        ->and(decrypt($user->two_factor_recovery_codes))->toBe('["original-code"]');
});

function enrollSsoEmailTestPasskey(User $user, string $credential): Passkey
{
    return $user->passkeys()->create([
        'name' => $credential,
        'credential_id' => $credential,
        'credential' => ['publicKeyCredentialId' => $credential],
    ]);
}

function resetPasswordFromCurrentMailbox(TestCase $test, User $user): void
{
    config(['session.serialization' => 'json']);
    $test->post(route('password.update'), [
        'email' => $user->email,
        'token' => Password::broker()->createToken($user),
        'password' => 'current-mailbox-password',
        'password_confirmation' => 'current-mailbox-password',
    ])->assertSessionHasNoErrors()->assertRedirect(route('login'));
}
