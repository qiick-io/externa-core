<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Spatie\Activitylog\Models\Activity;

/*
 * NIST SP 800-63B-4 password policy and Argon2id hashing: Argon2id writes, a legacy bcrypt
 * hash of fewer than 72 bytes verifies and moves to Argon2id at sign-in.
 */

function passwordPasses(string $password): bool
{
    return Validator::make(['password' => $password], ['password' => [Password::defaults()]])->passes();
}

function storeRawPasswordHash(User $user, string $hash): void
{
    // The hashed cast refuses a hash of another algorithm, so write the column directly, as a 1.5 install would.
    DB::table('users')->where('id', $user->getKey())->update(['password' => $hash]);
}

it('accepts 15 characters with no composition and refuses 14', function () {
    expect(passwordPasses('harbour lantern'))->toBeTrue()
        ->and(passwordPasses('harbourlantern'))->toBeFalse()
        ->and(passwordPasses(str_repeat('é', 15)))->toBeTrue();
});

it('accepts a long passphrase of 72 bytes or more', function () {
    expect(passwordPasses(str_repeat('a', 100)))->toBeTrue()
        ->and(passwordPasses(str_repeat('é', 60)))->toBeTrue();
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

it('writes Argon2id and still verifies a legacy bcrypt hash', function () {
    expect(password_get_info(Hash::make('harbour lantern copper'))['algoName'])->toBe('argon2id')
        ->and(Hash::check('harbour lantern copper', password_hash('harbour lantern copper', PASSWORD_BCRYPT, ['cost' => 5])))->toBeTrue();
});

it('signs in with a legacy bcrypt hash and rewrites it as Argon2id', function () {
    $this->seed(PermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo(PermissionEnum::CanShowDashboard->value);
    storeRawPasswordHash($user, password_hash('harbour lantern copper', PASSWORD_BCRYPT, ['cost' => 5]));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'harbour lantern copper']);

    $this->assertAuthenticatedAs($user);
    expect(password_get_info((string) DB::table('users')->where('id', $user->getKey())->value('password'))['algoName'])->toBe('argon2id');
});

it('refuses a legacy bcrypt password of 72 bytes or more and leaves its hash alone', function () {
    $user = User::factory()->create();
    $password = str_repeat('a', 80);
    $stored = password_hash($password, PASSWORD_BCRYPT, ['cost' => 5]);
    storeRawPasswordHash($user, $stored);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => $password]);

    $this->assertGuest();
    expect(DB::table('users')->where('id', $user->getKey())->value('password'))->toBe($stored);
});

it('refuses a wrong password against an Argon2id hash', function () {
    $user = User::factory()->create();
    storeRawPasswordHash($user, password_hash('harbour lantern copper', PASSWORD_ARGON2ID));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'harbour lantern coppe']);

    $this->assertGuest();
});

it('hashes a hash-shaped password from an administrator instead of storing it as given', function () {
    $this->seed(PermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->givePermissionTo([PermissionEnum::CanCreateUsers->value, PermissionEnum::CanEditUsers->value]);
    $user = User::factory()->create();
    $hashShaped = Hash::make('someone else entirely');

    $this->actingAs($admin)->put(route('users.update', $user), ['first_name' => 'Edited', 'password' => $hashShaped]);

    $stored = $user->refresh()->password;
    expect($stored)->not->toBe($hashShaped)
        ->and(Hash::check($hashShaped, $stored))->toBeTrue()
        ->and(Hash::check('someone else entirely', $stored))->toBeFalse();
});

it('keeps the breach check of a 1.5 install that had saved strong, and only that one', function (string $stored, bool $isEnabled) {
    app(SettingsRepositoryService::class)->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'password_policy', $stored);
    app()->forgetScopedInstances();

    expect(app(ProjectSettingsService::class)->security()->isBreachCheckEnabled())->toBe($isEnabled);
})->with([['strong', true], ['medium', false], ['weak', false]]);

it('logs each breach check change with its old and new value', function () {
    $this->seed(PermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->givePermissionTo(PermissionEnum::CanManageProjectSettings->value);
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
