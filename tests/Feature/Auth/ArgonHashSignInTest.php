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

it('signs in with an Argon2id hash and leaves it as Argon2id', function () {
    $stored = password_hash('harbour lantern copper', PASSWORD_ARGON2ID);
    $user = userWithStoredHash($stored);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'harbour lantern copper']);

    $this->assertAuthenticatedAs($user);
    expect(storedHash($user))->toBe($stored);
});

it('refuses a wrong password against an Argon2id hash', function () {
    $user = userWithStoredHash(password_hash('harbour lantern copper', PASSWORD_ARGON2ID));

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

it('still writes bcrypt', function () {
    expect(password_get_info(Hash::make('harbour lantern copper'))['algoName'])->toBe('bcrypt')
        ->and(Hash::check('harbour lantern copper', password_hash('harbour lantern copper', PASSWORD_ARGON2ID)))->toBeTrue();
});
