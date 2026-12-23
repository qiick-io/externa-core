<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * A keyed hash of the email or username typed at a failed sign-in. It shows that attempts aimed at
 * the same account, and cannot be turned back into the value without APP_KEY.
 */
final class SignInIdentifierService
{
    private const string CONTEXT = 'externa.failed-sign-in.v1';

    private const int HASH_LENGTH = 32;

    public function hash(string $identifier): string
    {
        return $this->hashWith(config()->string('app.key'), $identifier);
    }

    /** @return list<string> the hash under the current key and every previous one */
    public function knownHashes(string $identifier): array
    {
        $keys = [config()->string('app.key'), ...array_values(array_filter(config()->array('app.previous_keys'), is_string(...)))];

        return array_map(fn (string $key): string => $this->hashWith($key, $identifier), $keys);
    }

    private function hashWith(string $key, string $identifier): string
    {
        return substr(hash_hmac('sha256', self::CONTEXT.'|'.mb_strtolower(trim($identifier)), $key), 0, self::HASH_LENGTH);
    }
}
