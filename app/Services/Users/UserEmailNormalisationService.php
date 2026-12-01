<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Exceptions\UserEmailCaseDuplicatesException;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Brings stored `users.email` values to the users standard's canonical form
 * (lower-cased, trimmed) on an installation that predates it (Externa 1.5 and older).
 *
 * Works on raw rows, soft-deleted accounts included, because the case-insensitive
 * unique constraint added afterwards covers every row. It never merges, renames or
 * deletes an account: when two accounts share an address it stops and reports them.
 */
final class UserEmailNormalisationService
{
    /**
     * @throws UserEmailCaseDuplicatesException when two accounts share an email in canonical form
     */
    public function assertNoCaseDuplicates(): void
    {
        $duplicateAccountGroups = $this->caseDuplicateAccountGroups();

        if ($duplicateAccountGroups !== []) {
            throw UserEmailCaseDuplicatesException::forGroups($duplicateAccountGroups);
        }
    }

    /**
     * Accounts grouped by canonical email, only the groups with more than one account.
     *
     * @return list<list<array{id: int, public_id: string|null}>>
     */
    public function caseDuplicateAccountGroups(): array
    {
        // shortcut: holds one entry per user in memory, fine for a users table of a self-hosted
        // install (tens of thousands of rows); switch to a GROUP BY on lower(trim(email)) beyond that.
        $accountsByCanonicalEmail = [];

        foreach (DB::table('users')->select(['id', 'public_id', 'email'])->lazyById(500) as $userRow) {
            $accountsByCanonicalEmail[User::normaliseEmail((string) $userRow->email)][] = [
                'id' => (int) $userRow->id,
                'public_id' => $userRow->public_id === null ? null : (string) $userRow->public_id,
            ];
        }

        return array_values(array_filter(
            $accountsByCanonicalEmail,
            static fn (array $accounts): bool => count($accounts) > 1,
        ));
    }

    /**
     * Rewrite every stored email that is not in canonical form. Idempotent.
     *
     * @return int Number of rows written
     */
    public function normaliseStoredEmails(): int
    {
        $writtenCount = 0;

        foreach (DB::table('users')->select(['id', 'email'])->lazyById(500) as $userRow) {
            $canonicalEmail = User::normaliseEmail((string) $userRow->email);

            if ($canonicalEmail === $userRow->email) {
                continue;
            }

            DB::table('users')->where('id', $userRow->id)->update(['email' => $canonicalEmail]);
            $writtenCount++;
        }

        return $writtenCount;
    }
}
