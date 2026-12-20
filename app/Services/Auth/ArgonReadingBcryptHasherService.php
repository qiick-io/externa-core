<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Hashing\BcryptHasher;
use Normalizer;

/**
 * Writes bcrypt and reads bcrypt and Argon2id, nothing else (Externa 1.5.11).
 *
 * Externa 1.6.0 hashes with Argon2id. Laravel's bcrypt hasher with `verify` on throws on such a
 * hash, and with `verify` off it hands any format to password_verify() (Argon2i, MD5-crypt, DES).
 * This hasher dispatches on the algorithm in the hash instead, so a rollback from 1.6.0 keeps
 * signing users in and no other format becomes valid.
 *
 * 1.6.0 hashes the NFKC form of a password, so an Argon2id hash is checked against that form and,
 * as 1.6.0 does for hashes older than its normalisation, against the raw bytes. A password that
 * NFKC changes (for example a ligature or a full-width letter) would otherwise fail here.
 */
final class ArgonReadingBcryptHasherService extends BcryptHasher
{
    /**
     * @param  string  $value
     * @param  string|null  $hashedValue
     * @param  array<string, mixed>  $options
     */
    public function check(#[\SensitiveParameter] $value, $hashedValue, array $options = []): bool
    {
        if (! is_string($hashedValue) || $hashedValue === '') {
            return false;
        }

        return match ($this->info($hashedValue)['algoName']) {
            'bcrypt' => parent::check($value, $hashedValue, $options),
            'argon2id' => $this->isArgon2idMatch($value, $hashedValue),
            default => false,
        };
    }

    /**
     * Never ask for a rehash of a hash this release only reads: it must stay as 1.6.0 wrote it.
     *
     * @param  string  $hashedValue
     * @param  array<string, mixed>  $options
     */
    public function needsRehash($hashedValue, array $options = []): bool
    {
        return $this->info((string) $hashedValue)['algoName'] === 'bcrypt' && parent::needsRehash($hashedValue, $options);
    }

    private function isArgon2idMatch(#[\SensitiveParameter] string $value, string $hash): bool
    {
        $normalized = Normalizer::normalize($value, Normalizer::FORM_KC);
        $normalized = is_string($normalized) ? $normalized : $value;

        return password_verify($normalized, $hash) || ($normalized !== $value && password_verify($value, $hash));
    }
}
