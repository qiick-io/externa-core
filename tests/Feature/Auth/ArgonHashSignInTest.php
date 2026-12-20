<?php

use App\Enums\PermissionEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/*
 * Externa 1.6.0 writes Argon2id hashes. 1.5.11 must still sign those users in, and must neither
 * turn the hash back into bcrypt nor change how bcrypt hashes behave.
 */

function userWithStoredHash(string $hash): User
{
    test()->seed(PermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo(PermissionEnum::CanShowDashboard->value);
    // The hashed cast refuses a hash of another algorithm, so write the column directly.
    DB::table('users')->where('id', $user->getKey())->update(['password' => $hash]);

    return $user;
}

function storedHash(User $user): string
{
    return (string) DB::table('users')->where('id', $user->getKey())->value('password');
}

/*
 * Hashes written by Externa 1.6.0's Argon2id hasher (qiick/laravel-access 1.0.0-rc.4), which hashes
 * the NFKC form of the password. The second password changes under NFKC (ligature and full-width).
 */
const HASH_WRITTEN_BY_1_6 = '$argon2id$v=19$m=65536,t=4,p=1$1pzniiasdKpekqmIVHHjJg$1jRz3i0yuVfCpoqYzeR4uMVQDDUBdBZNk5T+9VhcmNs';
const NON_NFKC_PASSWORD = "\u{FB01}nancial \u{FF46}\u{FF55}\u{FF4C}\u{FF4C} width pass";
const NON_NFKC_HASH_WRITTEN_BY_1_6 = '$argon2id$v=19$m=65536,t=4,p=1$9AQo3yYlcOmo77+FxsGmuA$9nCWMvFQuEpY79J0zoxtd4uMcFWjS7LeXkxiA6vidyc';

it('signs in with an Argon2id hash written by 1.6.0 and leaves it as it is', function () {
    $stored = HASH_WRITTEN_BY_1_6;
    $user = userWithStoredHash($stored);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'harbour lantern copper']);

    $this->assertAuthenticatedAs($user);
    expect(storedHash($user))->toBe($stored);
});

it('signs in with a 1.6.0 Argon2id hash of a password that NFKC changes', function () {
    $user = userWithStoredHash(NON_NFKC_HASH_WRITTEN_BY_1_6);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => NON_NFKC_PASSWORD]);

    $this->assertAuthenticatedAs($user);
    expect(storedHash($user))->toBe(NON_NFKC_HASH_WRITTEN_BY_1_6);
});

it('signs in with a raw-byte Argon2id hash of a password that NFKC changes', function () {
    $user = userWithStoredHash(password_hash(NON_NFKC_PASSWORD, PASSWORD_ARGON2ID));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => NON_NFKC_PASSWORD]);

    $this->assertAuthenticatedAs($user);
});

it('refuses a wrong password against an Argon2id hash', function () {
    $user = userWithStoredHash(HASH_WRITTEN_BY_1_6);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'harbour lantern coppe']);

    $this->assertGuest();
});

it('signs in with a bcrypt hash and does not rewrite it', function () {
    $stored = password_hash('harbour lantern copper', PASSWORD_BCRYPT, ['cost' => 5]);
    $user = userWithStoredHash($stored);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'harbour lantern copper']);

    $this->assertAuthenticatedAs($user);
    expect(storedHash($user))->toBe($stored);
});

it('still writes bcrypt and reads a 1.6.0 Argon2id hash', function () {
    expect(password_get_info(Hash::make('harbour lantern copper'))['algoName'])->toBe('bcrypt')
        ->and(Hash::check('harbour lantern copper', HASH_WRITTEN_BY_1_6))->toBeTrue();
});

it('reads only bcrypt and Argon2id hashes', function (string $hash) {
    expect(Hash::check('harbour lantern copper', $hash))->toBeFalse();
})->with([
    'argon2i' => fn () => password_hash('harbour lantern copper', PASSWORD_ARGON2I),
    'md5-crypt' => fn () => crypt('harbour lantern copper', '$1$saltsalt$'),
    'sha512-crypt' => fn () => crypt('harbour lantern copper', '$6$saltsalt$'),
    'plain text' => 'harbour lantern copper',
    'empty' => '',
]);

it('refuses to sign in with a hash of another format', function () {
    $user = userWithStoredHash(password_hash('harbour lantern copper', PASSWORD_ARGON2I));

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'harbour lantern copper']);

    $this->assertGuest();
});

it('keeps the BCRYPT_LIMIT setting for new hashes', function () {
    config(['hashing.bcrypt.limit' => 20]);
    Hash::forgetDrivers();

    expect(fn () => Hash::make(str_repeat('a', 21)))->toThrow(InvalidArgumentException::class);
});

it('holds a failed sign-in for the time budget, whichever hash path ran', function (string $password) {
    $user = userWithStoredHash(HASH_WRITTEN_BY_1_6);
    // Set here so an AUTH_TIMEBOX_DURATION in the environment cannot change the test.
    config(['auth.timebox_duration' => 400000]);
    $budget = 400000;
    $started = hrtime(true);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => $password]);

    $this->assertGuest();
    expect((hrtime(true) - $started) / 1000)->toBeGreaterThanOrEqual($budget * 0.95);
})->with(['one pass (ASCII)' => 'wrong ascii password', 'two passes (NFKC changes it)' => NON_NFKC_PASSWORD]);
