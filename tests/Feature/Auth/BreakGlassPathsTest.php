<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Http\Middleware\RequireSensitiveIdentityMiddleware;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\OidcBreakGlassPolicyService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Crypt;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->withoutVite();
    $this->withoutMiddleware(RequireSensitiveIdentityMiddleware::class);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'oidc_enabled' => true, 'oidc_issuer' => 'https://idp.example.com', 'oidc_client_id' => 'externa-app',
        'oidc_client_secret' => Crypt::encryptString('secret'), 'oidc_only' => true,
    ]);
    $this->actor = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
});

function lastBreakGlass(bool $hasPasskey): User
{
    $user = ($hasPasskey ? User::factory() : User::factory()->withTwoFactor())->create()->assignRole(RoleEnum::SuperAdmin->value);

    if ($hasPasskey) {
        $user->passkeys()->create(['name' => 'Key', 'credential_id' => 'key-'.$user->id, 'credential' => ['publicKeyCredentialId' => 'key']]);
    }

    return $user->refresh();
}

/*
 * The request checks run before the locks. Here another request takes away the second break-glass
 * account after them, so only the check inside the transaction can refuse.
 */
it('refuses a change that passed its checks before the other break-glass account was gone', function (array $payload, string $errorField): void {
    $user = lastBreakGlass(hasPasskey: true);
    $other = lastBreakGlass(hasPasskey: false);
    $payload = isset($payload['role']) ? ['role_ids' => [Role::query()->where('name', $payload['role'])->sole()->id]] : $payload;
    // The first write of the change, so after its checks.
    User::updating(fn () => User::query()->whereKey($other->id)->toBase()->update(['is_active' => false]));

    $this->actingAs($this->actor)->put(route('users.update', $user), [...$payload, 'first_name' => 'Changed'])->assertSessionHasErrors($errorField);

    expect(app(OidcBreakGlassPolicyService::class)->isBreakGlassAccount(User::query()->findOrFail($user->id)))->toBeTrue();
})->with([
    'deactivate' => [['is_active' => false], 'is_active'],
    'demote' => [['role' => RoleEnum::Reader->value], 'role_ids'],
]);

it('keeps the last break-glass account when an administrator changes its email', function (bool $hasPasskey): void {
    $user = lastBreakGlass($hasPasskey);

    $this->actingAs($this->actor)->put(route('users.update', $user), ['email' => 'new@example.test'])->assertSessionHasNoErrors();

    $user = User::query()->findOrFail($user->id);
    expect($user->email)->toBe('new@example.test')->and(app(OidcBreakGlassPolicyService::class)->isBreakGlassAccount($user))->toBeTrue();
})->with(['authenticator app' => false, 'passkey' => true]);

it('allows the change without SSO-only mode or with another break-glass account', function (bool $isSsoOnly): void {
    $user = lastBreakGlass(hasPasskey: false);

    if ($isSsoOnly) {
        lastBreakGlass(hasPasskey: true);
    } else {
        app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', ['oidc_only' => false]);
    }

    $this->actingAs($this->actor)->put(route('users.update', $user), ['is_active' => false])->assertSessionHasNoErrors();

    expect($user->fresh()->is_active)->toBeFalse();
})->with(['another account' => true, 'mode off' => false]);
