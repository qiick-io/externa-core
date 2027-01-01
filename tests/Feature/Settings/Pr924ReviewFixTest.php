<?php

declare(strict_types=1);

/**
 * Regression coverage for the four review findings on #924 (F1–F4).
 * Each case asserts the fixed behaviour.
 */

use App\Enums\PermissionEnum;
use App\Http\Middleware\RequireRecentAuthenticationMiddleware;
use App\Models\Role;
use App\Models\User;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->withoutVite();
});

/**
 * F1: SSO-only accounts (password null) reach Account → Sessions via recent auth,
 * without the password confirmation form they cannot complete.
 */
test('F1 sso-only user can open sessions after recent authentication and must confirm revocation separately', function (): void {
    $this->confirmSensitiveRequests(false);
    $user = User::factory()->create(['password' => null]);
    $ssoStamp = [RequireRecentAuthenticationMiddleware::SSO_AUTHENTICATED_AT_SESSION_KEY => time()];

    $this->actingAs($user)
        ->withSession($ssoStamp)
        ->get(route('sessions.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/sessions')
            ->has('sessions'));

    $this->deleteJson(route('sessions.destroy-others'))
        ->assertStatus(423)
        ->assertJsonPath('code', 'identity_confirmation_required')
        ->assertJsonPath('purpose', 'sessions.destroy-others');
});

test('F1 sso-only user without an sso stamp is sent to re-authenticate', function (): void {
    $user = User::factory()->create(['password' => null]);

    $this->actingAs($user)
        ->get(route('sessions.index'))
        ->assertRedirect(route('login'));

    $this->assertAuthenticatedAs($user);
});

/**
 * F2: a legacy username that misses the fleet regex must not block unrelated profile saves.
 */
test('F2 legacy username allows saving an unrelated profile change', function (string $legacyUsername): void {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['username' => $legacyUsername]);
    $user->refresh();

    $this->actingAs($user)
        ->patch(route('profile.update'), [
            'first_name' => 'Renamed',
            'last_name' => $user->last_name,
            'email' => $user->email,
            'username' => $user->username,
            'locale' => 'en',
            'timezone' => 'UTC',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('profile.edit'));

    expect($user->refresh()->first_name)->toBe('Renamed')
        ->and($user->username)->toBe($legacyUsername);
})->with([
    'space' => ['john doe'],
    'too short' => ['jd'],
    'at sign' => ['john@corp'],
    'too long' => [str_repeat('a', 40)],
]);

/**
 * F3: an unchanged legacy casing survives an unrelated admin edit (mutator must not rewrite).
 * Case-variant twins (`alice` + `Alice`) only exist on case-sensitive unique indexes
 * (SQLite / PostgreSQL); MySQL / MariaDB refuse the second insert.
 */
test('F3 admin edit keeps stored username casing without unique index collision', function (): void {
    $this->seed(PermissionSeeder::class);

    $role = Role::query()->firstOrCreate([
        'name' => 'probe-user-editor',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanEditUsers->value]);
    $actor = User::factory()->create();
    $actor->syncRoles([$role]);

    $upper = User::factory()->create();
    DB::table('users')->where('id', $upper->id)->update(['username' => 'Alice']);

    $driver = DB::connection()->getDriverName();
    $lower = null;

    if (! in_array($driver, ['mysql', 'mariadb'], true)) {
        $lower = User::factory()->create();
        DB::table('users')->where('id', $lower->id)->update(['username' => 'alice']);
    }

    $this->actingAs($actor)
        ->put(route('users.update', $upper), [
            'first_name' => 'Edited',
            'username' => 'Alice',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($upper->refresh()->first_name)->toBe('Edited')
        ->and($upper->username)->toBe('Alice');

    if ($lower !== null) {
        expect($lower->refresh()->username)->toBe('alice');
    }
});

test('F3 changing a username to a case-insensitive collision returns a validation error', function (): void {
    $this->seed(PermissionSeeder::class);

    $role = Role::query()->firstOrCreate([
        'name' => 'probe-user-editor-collision',
        'guard_name' => config('auth.defaults.guard', 'web'),
    ]);
    $role->syncPermissions([PermissionEnum::CanEditUsers->value]);
    $actor = User::factory()->create();
    $actor->syncRoles([$role]);

    $lower = User::factory()->create();
    $other = User::factory()->create();
    DB::table('users')->where('id', $lower->id)->update(['username' => 'alice']);
    DB::table('users')->where('id', $other->id)->update(['username' => 'bob']);

    $this->actingAs($actor)
        ->put(route('users.update', $other), [
            'first_name' => $other->first_name,
            'username' => 'Alice',
        ])
        ->assertSessionHasErrors('username');

    expect($other->refresh()->username)->toBe('bob');
});

/**
 * F4: registration without a last_name key creates the account.
 */
test('F4 registration without a last_name key creates the user', function (): void {
    app(SettingsRepositoryService::class)->set(
        SettingsRepositoryService::SCOPE_PROJECT,
        'project',
        'registration_enabled',
        true,
    );

    $this->post(route('register.store'), [
        'first_name' => 'Solo',
        'email' => 'solo@example.com',
        'password' => 'Password1!x-long',
        'password_confirmation' => 'Password1!x-long',
    ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    $created = User::query()->where('email', 'solo@example.com')->first();

    expect($created)->not->toBeNull()
        ->and($created?->first_name)->toBe('Solo')
        ->and($created?->last_name)->toBeNull();
});
