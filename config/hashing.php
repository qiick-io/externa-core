<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Password hashing: preparation for Argon2id (Externa 1.5.11)
|--------------------------------------------------------------------------
|
| Externa 1.6.0 hashes passwords with Argon2id. This patch makes 1.5.x read
| those hashes, so a rollback from 1.6.0, or a 1.5.11 process still running
| next to a 1.6.0 one during a deploy, never locks a user out:
|
| - New hashes stay bcrypt. The driver is fixed here, not read from the
|   environment: an Argon2id write by this release would be rewritten as bcrypt
|   by any older process.
| - `bcrypt.verify` is off. Laravel's default is on, and then the bcrypt hasher
|   throws on an Argon2id hash. Off, it falls back to PHP's password_verify(),
|   which reads the algorithm from the hash itself.
| - `rehash_on_login` is off, so a sign-in never rewrites an Argon2id hash as
|   bcrypt. bcrypt keeps only the first 72 bytes of a password, so that rewrite
|   would also break longer passwords.
|
| Externa 1.6.0 deletes this file.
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
