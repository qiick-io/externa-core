<?php

declare(strict_types=1);

namespace App\Services\Users;

use App\Exceptions\UserEmailCaseDuplicatesException;
use App\Services\Files\TemporaryRecordSpoolService;
use Illuminate\Database\Query\Builder;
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
 *
 * @phpstan-type EmailEntry array{id: int, public_id: string|null, key: string}
 */
final class UserEmailNormalisationService
{
    private const int DIAGNOSTIC_LIMIT = 100;

    private const int BATCH_SIZE = 250;

    /**
     * Collations under which `users.email` compares case-sensitively on MySQL and MariaDB.
     */
    private const CASE_SENSITIVE_COLLATION_PATTERN = '/(_bin|_cs)$/';

    public const CASE_INSENSITIVE_INDEX = 'users_email_lower_unique';

    /**
     * Check, rewrite and constrain in one transaction: a concurrent writer cannot slip a
     * colliding address in before the index exists, and a failure leaves no email changed.
     * PostgreSQL and SQLite run the `CREATE INDEX` inside it; MySQL and MariaDB need none.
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
            $writtenCount = $this->normaliseStoredEmails();
            $this->addCaseInsensitiveIndex();

            return $writtenCount;
        });
    }

    /**
     * A unique index on lower(email) on PostgreSQL and SQLite. `CREATE INDEX` never rebuilds
     * the table, unlike a SQLite `->change()`. Re-runnable.
     */
    public function addCaseInsensitiveIndex(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite'], true)
            && ! DB::connection()->getSchemaBuilder()->hasIndex('users', self::CASE_INSENSITIVE_INDEX)) {
            DB::connection()->statement('CREATE UNIQUE INDEX '.self::CASE_INSENSITIVE_INDEX.' ON users (lower(email))');
        }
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
     * decides it: the released canonical form (PHP) and the database's own
     * comparison of `LOWER(TRIM(email))` (MySQL's `_ci` collations also fold accents).
     *
     * @return list<list<array{id: int, public_id: string|null}>>
     */
    public function caseDuplicateAccountGroups(): array
    {
        return DB::transaction(function (): array {
            $groups = $this->canonicalDuplicateGroups();

            foreach ($this->databaseCollidingEmailKeys() as $key) {
                $this->recordDuplicateGroup($groups, DB::table('users')->whereRaw('LOWER(TRIM(email)) = ?', [$key]));
            }

            return array_slice(array_values($groups), 0, self::DIAGNOSTIC_LIMIT);
        });
    }

    /** @return array<string, list<array{id: int, public_id: string|null}>> */
    private function canonicalDuplicateGroups(): array
    {
        $sorted = $this->sortedEmailEntries();
        if ($sorted === null) {
            return [];
        }

        $groups = [];
        $group = [];
        $previousKey = null;
        foreach ($sorted->records() as $entry) {
            if ($entry['key'] !== $previousKey) {
                if (count($group) > 1) {
                    $groups[implode(',', array_column($group, 'id'))] = $group;
                    if (count($groups) === self::DIAGNOSTIC_LIMIT) {
                        return $groups;
                    }
                }

                $previousKey = $entry['key'];
                $group = [];
            }

            if (count($group) < self::DIAGNOSTIC_LIMIT) {
                $group[] = ['id' => $entry['id'], 'public_id' => $entry['public_id']];
            }
        }

        if (count($group) > 1) {
            $groups[implode(',', array_column($group, 'id'))] = $group;
        }

        return $groups;
    }

    /**
     * Merge each sorted batch into runs of doubling size. Binary ordering preserves PHP's exact
     * canonical equality across batches, with one open run per size and only one batch in memory.
     *
     * @return TemporaryRecordSpoolService<covariant EmailEntry>|null
     */
    private function sortedEmailEntries(): ?TemporaryRecordSpoolService
    {
        $runs = [];
        DB::table('users')->select(['id', 'public_id', 'email'])->lockForUpdate()
            ->chunkById(self::BATCH_SIZE, function ($users) use (&$runs): void {
                $entries = $users->map(static fn (\stdClass $row): array => [
                    'id' => (int) $row->id,
                    'public_id' => $row->public_id === null ? null : (string) $row->public_id,
                    'key' => bin2hex(self::canonicalEmail((string) $row->email)),
                ])->all();
                usort($entries, self::compareEmailEntries(...));

                /** @var TemporaryRecordSpoolService<EmailEntry> $run */
                $run = new TemporaryRecordSpoolService;
                foreach ($entries as $entry) {
                    $run->append($entry);
                }

                $level = 0;
                while (isset($runs[$level])) {
                    $run = $this->mergeEmailRuns($runs[$level], $run);
                    unset($runs[$level]);
                    $level++;
                }
                $runs[$level] = $run;
            });

        ksort($runs);
        $sorted = null;
        foreach ($runs as $run) {
            $sorted = $sorted === null ? $run : $this->mergeEmailRuns($run, $sorted);
        }

        return $sorted;
    }

    /**
     * @param  TemporaryRecordSpoolService<covariant EmailEntry>  $leftRun
     * @param  TemporaryRecordSpoolService<covariant EmailEntry>  $rightRun
     * @return TemporaryRecordSpoolService<EmailEntry>
     */
    private function mergeEmailRuns(TemporaryRecordSpoolService $leftRun, TemporaryRecordSpoolService $rightRun): TemporaryRecordSpoolService
    {
        /** @var TemporaryRecordSpoolService<EmailEntry> $merged */
        $merged = new TemporaryRecordSpoolService;
        $left = $leftRun->records();
        $right = $rightRun->records();

        while ($left->valid() && $right->valid()) {
            $next = self::compareEmailEntries($left->current(), $right->current()) <= 0 ? $left : $right;
            $merged->append($next->current());
            $next->next();
        }

        foreach ([$left, $right] as $remaining) {
            while ($remaining->valid()) {
                $merged->append($remaining->current());
                $remaining->next();
            }
        }

        return $merged;
    }

    /**
     * @param  EmailEntry  $left
     * @param  EmailEntry  $right
     */
    private static function compareEmailEntries(array $left, array $right): int
    {
        return strcmp($left['key'], $right['key']) ?: $left['id'] <=> $right['id'];
    }

    /** @param array<string, list<array{id: int, public_id: string|null}>> $groups */
    private function recordDuplicateGroup(array &$groups, Builder $accounts): void
    {
        $rows = $accounts->orderBy('id')->limit(self::DIAGNOSTIC_LIMIT)->get(['id', 'public_id']);
        $groups[$rows->pluck('id')->implode(',')] = array_values($rows->map(static fn (\stdClass $row): array => [
            'id' => (int) $row->id,
            'public_id' => $row->public_id === null ? null : (string) $row->public_id,
        ])->all());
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

        foreach (DB::table('users')->select(['id', 'email'])->lazyById(self::BATCH_SIZE) as $userRow) {
            $storedEmail = (string) $userRow->email;
            $canonicalEmail = self::canonicalEmail($storedEmail);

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
                throw $this->collisionFoundWhileWriting((int) $userRow->id, $canonicalEmail);
            }

            // Tokens under either spelling: one under the new spelling may belong to another
            // (deleted) account and must not start resetting this one.
            DB::table((string) config('auth.passwords.users.table', 'password_reset_tokens'))
                ->whereIn('email', [$storedEmail, $canonicalEmail])
                ->delete();
        }

        return $writtenCount;
    }

    /** The historical rewrite keeps the original trim and casing rules on future installs. */
    private static function canonicalEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * The unique index refused a rewrite the preflight did not foresee (a MySQL `_ci`
     * collation can fold what PHP keeps apart, such as accents after other whitespace).
     * MySQL keeps the transaction usable after a failed statement, so the other account
     * can be named; the transaction then rolls every rewrite back.
     */
    private function collisionFoundWhileWriting(int $userId, string $canonicalEmail): RuntimeException
    {
        $collidingAccount = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? DB::table('users')->select(['id', 'public_id'])->where('email', $canonicalEmail)->where('id', '!=', $userId)->first()
            : null;
        $writtenAccount = DB::table('users')->select(['id', 'public_id'])->where('id', $userId)->first();

        if ($collidingAccount === null || $writtenAccount === null) {
            return new RuntimeException(
                "users row {$userId}: its normalised email collides with another account under the database's comparison. No email was changed; resolve the pair and run the upgrade again.",
            );
        }

        $accountOf = static fn (\stdClass $userRow): array => [
            'id' => (int) $userRow->id,
            'public_id' => $userRow->public_id === null ? null : (string) $userRow->public_id,
        ];

        return UserEmailCaseDuplicatesException::forGroups([[$accountOf($collidingAccount), $accountOf($writtenAccount)]]);
    }

    /**
     * Normalised keys that the database itself sees twice, under its own collation.
     *
     * @return list<string>
     */
    private function databaseCollidingEmailKeys(): array
    {
        return array_values(DB::table('users')
            ->useWritePdo()
            ->selectRaw('LOWER(TRIM(email)) AS email_key')
            ->groupByRaw('LOWER(TRIM(email))')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('email_key')->limit(self::DIAGNOSTIC_LIMIT)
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
