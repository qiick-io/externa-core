<?php

declare(strict_types=1);

use App\Actions\Fortify\ResetUserPassword;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\Role;
use App\Models\User;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/*
 * NIST SP 800-63B-4 password policy and the Argon2id rollout.
 */

function passwordPasses(string $password): bool
{
    return Validator::make(['password' => $password], ['password' => [Password::defaults()]])->passes();
}

function storeRawPasswordHash(User $user, string $hash): void
{
    // Write the fixture as it was stored by the earlier release.
    DB::table('users')->where('id', $user->getKey())->update(['password' => $hash]);
}

it('accepts 15 characters with no composition and refuses 14', function () {
    expect(passwordPasses('harbour lantern'))->toBeTrue()
        ->and(passwordPasses('harbourlantern'))->toBeFalse()
        ->and(passwordPasses(str_repeat('é', 15)))->toBeTrue();
});

it('accepts long and multibyte passwords within the character limit', function () {
    expect(passwordPasses(str_repeat('a', 71)))->toBeTrue()
        ->and(passwordPasses(str_repeat('a', 72)))->toBeTrue()
        ->and(passwordPasses(str_repeat('é', 36)))->toBeTrue()
        ->and(passwordPasses(str_repeat('é', 129)))->toBeFalse();
});

it('reads a stored weak or medium policy as strong without rewriting the row', function (string $stored) {
    app(SettingsRepositoryService::class)->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'password_policy', $stored);
    app()->forgetScopedInstances();

    expect(app(ProjectSettingsService::class)->security()->passwordPolicy())->toBe('strong')
        ->and(passwordPasses('Short1!x'))->toBeFalse()
        ->and(app(SettingsRepositoryService::class)->get(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'password_policy'))->toBe($stored);
})->with(['weak', 'medium']);

it('makes no breach lookup unless the operator turns breach_check on', function () {
    Http::preventStrayRequests();
    $suffix = strtoupper(substr(sha1('harbour lantern copper'), 5));
    Http::fake(['api.pwnedpasswords.com/*' => Http::response("{$suffix}:42\r\n")]);

    expect(passwordPasses('harbour lantern copper'))->toBeTrue();
    Http::assertNothingSent();

    app(SettingsRepositoryService::class)->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'breach_check', true);
    app()->forgetScopedInstances();

    expect(passwordPasses('harbour lantern copper'))->toBeFalse();
    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://api.pwnedpasswords.com/range/'.strtoupper(substr(sha1('harbour lantern copper'), 0, 5))));
});

it('writes Argon2id and verifies bcrypt hashes from the previous release', function () {
    expect(password_get_info(Hash::make('harbour lantern copper'))['algoName'])->toBe('argon2id')
        ->and(Hash::check('harbour lantern copper', password_hash('harbour lantern copper', PASSWORD_BCRYPT, ['cost' => 5])))->toBeTrue();
});

it('signs in with Argon2id and upgrades a legacy bcrypt hash', function (string $algorithm, array $options) {
    $this->seed(PermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo(PermissionEnum::CanShowDashboard->value);
    $stored = password_hash('harbour lantern copper', $algorithm, $options);
    storeRawPasswordHash($user, $stored);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'harbour lantern copper']);

    $this->assertAuthenticatedAs($user);
    $hash = (string) DB::table('users')->where('id', $user->getKey())->value('password');
    expect(password_get_info($hash)['algoName'])->toBe('argon2id')
        ->and(Hash::check('harbour lantern copper', $hash))->toBeTrue();
    if ($algorithm === PASSWORD_BCRYPT) {
        expect($hash)->not->toBe($stored);
    }
})->with([
    'argon2id' => [PASSWORD_ARGON2ID, []],
    'bcrypt at another cost' => [PASSWORD_BCRYPT, ['cost' => 5]],
]);

it('preserves a legacy hash if the long password requires a reset', function () {
    $user = User::factory()->create();
    $password = str_repeat('a', 73);
    $stored = password_hash(substr($password, 0, 72), PASSWORD_BCRYPT, ['cost' => 5]);
    storeRawPasswordHash($user, $stored);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => $password]);

    $this->assertGuest();
    expect($user->refresh()->password)->toBe($stored);
});

it('refuses a wrong password against an Argon2id hash', function () {
    $user = User::factory()->create();
    storeRawPasswordHash($user, password_hash('harbour lantern copper', PASSWORD_ARGON2ID));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'harbour lantern coppe']);

    $this->assertGuest();
});

it('refuses a hash-shaped password from an administrator instead of storing it as given', function () {
    $this->seed(PermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->givePermissionTo([PermissionEnum::CanCreateUsers->value, PermissionEnum::CanEditUsers->value]);
    $user = User::factory()->create();
    $stored = $user->password;

    $this->actingAs($admin)->put(route('users.update', $user), ['first_name' => 'Edited', 'password' => Hash::make('someone else entirely')])
        ->assertSessionHasErrors('password');

    expect($user->refresh()->password)->toBe($stored);
});

it('refuses common passwords and the name of the app', function (string $password) {
    app(SettingsRepositoryService::class)->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'app_name', 'Copper Harbour Lanterns');
    app()->forgetScopedInstances();

    expect(passwordPasses($password))->toBeFalse();
})->with(['passwordpassword', '123456789012345', 'aaaaaaaaaaaaaaaa', 'Copper-Harbour-Lanterns-2026']);

it('refuses the name and email address of the account the password is for', function (string $password) {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->confirmSensitiveRequests();
    $owner = ['first_name' => 'Marguerite', 'last_name' => 'Vanderbilt', 'email' => 'marguerite.v@example.com'];
    $admin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    $user = User::factory()->create($owner);
    $reader = Role::findByName(RoleEnum::Reader->value);

    $this->actingAs($admin)->put(route('users.update', $user), ['password' => $password])->assertSessionHasErrors('password');
    $this->post(route('users.store'), [...$owner, 'email' => 'MARGUERITE.v@example.com', 'password' => $password, 'role_ids' => [$reader->id]])->assertSessionHasErrors('password');
    expect(fn () => app(ResetUserPassword::class)->reset($user, ['password' => $password, 'password_confirmation' => $password]))
        ->toThrow(ValidationException::class);
})->with(['Marguerite-Vanderbilt-1', 'Marguerite.V@example.com']);

it('refuses a null character instead of failing to hash it', function () {
    $this->seed(PermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->givePermissionTo([PermissionEnum::CanCreateUsers->value]);

    expect(passwordPasses("harbour lantern\0copper"))->toBeFalse();

    $this->actingAs($admin)
        ->post(route('users.store'), ['first_name' => 'Nul', 'email' => 'nul@example.com', 'password' => "harbour lantern\0copper"])
        ->assertSessionHasErrors('password');
});

it('keeps the breach check of a 1.5 install that had saved strong, and only that one', function (string $stored, bool $isEnabled) {
    app(SettingsRepositoryService::class)->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'password_policy', $stored);
    app()->forgetScopedInstances();

    expect(app(ProjectSettingsService::class)->security()->isBreachCheckEnabled())->toBe($isEnabled);
})->with([['strong', true], ['medium', false], ['weak', false]]);

it('logs each breach check change with its old and new value', function () {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = User::factory()->create()->assignRole(RoleEnum::SuperAdmin->value);
    // MySQL's JSON column reorders object keys: sort them so the strict comparison is engine-independent.
    $latestChanges = fn (): mixed => collect(Activity::query()->where('event', 'settings_updated')->latest('id')->first()?->properties['changes'] ?? null)
        ->map(fn (array $change): array => Arr::sortRecursive($change))->sortKeys()->all() ?: null;

    $this->actingAs($admin)->put(route('project.security.update'), baseSecurityPayload(['breach_check' => true]))->assertSessionHasNoErrors();
    expect($latestChanges())->toBe(['breach_check' => ['new' => true, 'old' => false]]);

    $this->put(route('project.security.update'), baseSecurityPayload(['breach_check' => true, 'login_max_attempts' => 6]))->assertSessionHasNoErrors();
    expect($latestChanges())->toBeNull();

    $this->put(route('project.security.update'), baseSecurityPayload(['breach_check' => false]))->assertSessionHasNoErrors();
    expect($latestChanges())->toBe(['breach_check' => ['new' => false, 'old' => true]]);
});
