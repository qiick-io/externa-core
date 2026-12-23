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

test('a password reset removes mismatched links and establishes the current address', function () {
    $user = User::factory()->unverified()->create(['oidc_sub' => 'legacy-subject']);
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
