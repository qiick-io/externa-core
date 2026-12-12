<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Password hashing: preparation release for Argon2id
|--------------------------------------------------------------------------
|
| The next minor hashes with Argon2id (qiick/laravel-access). This release
| prepares for it, so a rollback to it, or a process of it still running next
| to a newer one, never breaks a sign-in:
|
| - New hashes stay bcrypt. The driver is fixed here, not read from the
|   environment, because an Argon2id write before the adoption release would
|   be rehashed back to bcrypt by any older process.
| - `bcrypt.verify` is off, so the bcrypt driver also verifies Argon2id hashes
|   (PHP's password_verify() reads the algorithm from the hash).
| - `rehash_on_login` is off, so a sign-in never turns an Argon2id hash back
|   into bcrypt. The Fortify login callback honours the same switch.
|
| The adoption release deletes this file; see UPGRADING.md.
*/

return [

    'driver' => 'bcrypt',

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        'verify' => false,
        'limit' => null,
    ],

    'argon' => [
        'memory' => 65536,
        'threads' => 1,
        'time' => 4,
        'verify' => true,
    ],

    'rehash_on_login' => false,

];
