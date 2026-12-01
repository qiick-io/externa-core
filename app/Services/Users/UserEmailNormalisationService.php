<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Exceptions\UserEmailCaseDuplicatesException;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Brings stored `users.email` values to the users standard's canonical form
 * (lower-cased, trimmed) on an installation that predates it (Externa 1.5 and older).
 *
 * Works on raw rows, soft-deleted accounts included, because the case-insensitive
 * unique constraint added afterwards covers every row. It never merges, renames or
 * deletes an account: when two accounts would share an address it stops and reports
 * them, before any write.
 */
final class UserEmailNormalisationService
{
    /**
     * Collations under which `users.email` compares case-sensitively on MySQL and MariaDB.
     */
    private const CASE_SENSITIVE_COLLATION_PATTERN = '/(_bin|_cs)$/';

    /**
     * Check, then rewrite, in one transaction: a concurrent writer cannot slip a colliding
     * address between the check and the rewrite, and a failure leaves no email changed.
     *
     * @return int Number of rows rewritten
     *
     * @throws UserEmailCaseDuplicatesException when two accounts would share an email
     * @throws RuntimeException when MySQL or MariaDB stores `users.email` case-sensitively
     */
    public function normalise(): int
    {
        $this->assertCaseInsensitiveCollation();

        return DB::transaction(function (): int {
            $this->assertNoCaseDuplicates();

            return $this->normaliseStoredEmails();
        });
    }

    /**
     * @throws UserEmailCaseDuplicatesException when two accounts would share an email
     */
    public function assertNoCaseDuplicates(): void
    {
        $duplicateAccountGroups = $this->caseDuplicateAccountGroups();

        if ($duplicateAccountGroups !== []) {
            throw UserEmailCaseDuplicatesException::forGroups($duplicateAccountGroups);
        }
    }

    /**
     * Accounts that would share an address once normalised, by either comparison that
     * decides it: the canonical form (PHP, the model's rule) and the database's own
     * comparison of `LOWER(TRIM(email))` (MySQL's `_ci` collations also fold accents).
     *
     * @return list<list<array{id: int, public_id: string|null}>>
     */
    public function caseDuplicateAccountGroups(): array
    {
        // shortcut: holds one entry per user in memory, fine for the users table of a
        // self-hosted install (tens of thousands of rows); page through it beyond that.
        $accountsById = [];
        $userIdsByCanonicalEmail = [];

        foreach (DB::table('users')->select(['id', 'public_id', 'email'])->lockForUpdate()->orderBy('id')->get() as $userRow) {
            $accountsById[(int) $userRow->id] = [
                'id' => (int) $userRow->id,
                'public_id' => $userRow->public_id === null ? null : (string) $userRow->public_id,
            ];
            $userIdsByCanonicalEmail[User::normaliseEmail((string) $userRow->email)][] = (int) $userRow->id;
        }

        $userIdGroups = array_filter($userIdsByCanonicalEmail, static fn (array $userIds): bool => count($userIds) > 1);

        foreach ($this->databaseCollidingEmailKeys() as $collidingEmailKey) {
            $userIdGroups[] = DB::table('users')
                ->whereRaw('LOWER(TRIM(email)) = ?', [$collidingEmailKey])
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn (mixed $userId): int => (int) $userId)
                ->all();
        }

        $uniqueUserIdGroups = [];

        foreach ($userIdGroups as $userIds) {
            sort($userIds);
            $uniqueUserIdGroups[implode(',', $userIds)] = $userIds;
        }

        return array_values(array_map(
            static fn (array $userIds): array => array_map(static fn (int $userId): array => $accountsById[$userId], $userIds),
            $uniqueUserIdGroups,
        ));
    }

    /**
     * Rewrite every stored email that is not in canonical form. Each update only applies
     * while the row still holds the value read, and the reset tokens of a rewritten
     * address go with it: they are keyed by the old spelling, and a fresh link works.
     *
     * @return int Number of rows rewritten
     */
    public function normaliseStoredEmails(): int
    {
        $writtenCount = 0;

        foreach (DB::table('users')->select(['id', 'email'])->orderBy('id')->get() as $userRow) {
            $storedEmail = (string) $userRow->email;
            $canonicalEmail = User::normaliseEmail($storedEmail);

            if ($canonicalEmail === $storedEmail) {
                continue;
            }

            try {
                $writtenCount += DB::table('users')
                    ->where('id', $userRow->id)
                    ->where('email', $storedEmail)
                    ->update(['email' => $canonicalEmail]);
            } catch (QueryException) {
                // The previous exception is dropped on purpose: its SQL carries the address.
                throw new RuntimeException(
                    "users row {$userRow->id}: its normalised email collides with another account under the database's comparison. No email was changed; resolve the pair and run the upgrade again.",
                );
            }

            DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))
                ->where('email', $storedEmail)
                ->delete();
        }

        return $writtenCount;
    }

    /**
     * Normalised keys that the database itself sees twice, under its own collation.
     *
     * @return list<string>
     */
    private function databaseCollidingEmailKeys(): array
    {
        return array_values(DB::table('users')
            ->selectRaw('LOWER(TRIM(email)) AS email_key')
            ->groupByRaw('LOWER(TRIM(email))')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('email_key')
            ->map(static fn (mixed $emailKey): string => (string) $emailKey)
            ->all());
    }

    /**
     * MySQL and MariaDB enforce the standard through the column's collation; a `_bin` or
     * `_cs` one (possible through `DB_COLLATION`) would keep accepting case variants.
     *
     * @throws RuntimeException before any write, naming the collation to change
     */
    private function assertCaseInsensitiveCollation(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $emailColumn = collect(DB::connection()->getSchemaBuilder()->getColumns('users'))
            ->firstWhere('name', 'email');
        $collation = (string) ($emailColumn['collation'] ?? '');

        if (preg_match(self::CASE_SENSITIVE_COLLATION_PATTERN, $collation) === 1) {
            throw new RuntimeException(
                "users.email uses the case-sensitive collation {$collation}. No email was changed. Change the column to a case-insensitive collation (for example utf8mb4_unicode_ci) after resolving any accounts that would then collide, and run the upgrade again.",
            );
        }
    }
}
