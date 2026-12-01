<?php

declare(strict_types=1);

use App\Services\Users\UserEmailNormalisationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Users standard (`.qiick/standards/users.md`) on a released schema: one account per
 * email whatever its case.
 *
 * 1. MySQL and MariaDB: stops before any write when `users.email` has a case-sensitive
 *    collation, naming it.
 * 2. Stops before any write when two accounts (soft-deleted included) would share an
 *    email once lower-cased and trimmed, by the model's rule or by the database's own
 *    comparison, naming them by id and public id; the operator resolves them and runs
 *    it again. No account is merged or removed.
 * 3. Rewrites stored emails to lower-case, trimmed, in the same transaction as the check,
 *    and drops the password reset tokens of a rewritten address.
 * 4. PostgreSQL and SQLite: a unique index on lower(email). `CREATE INDEX` never rebuilds
 *    the table, unlike a SQLite `->change()`. MySQL and MariaDB already compare through
 *    the column's `_ci` collation.
 *
 * The users date columns stay TIMESTAMP on MySQL and MariaDB (declared C79 divergence):
 * converting them in place collapses DST-overlap instants in a non-UTC session.
 *
 * Every step is re-runnable.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(UserEmailNormalisationService::class)->normalise();

        if (in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite'], true)
            && ! Schema::hasIndex('users', 'users_email_lower_unique')) {
            DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (lower(email))');
        }
    }

    /**
     * Removes the index. Emails stay lower-case: their original case is not kept, and the
     * previous release reads them the same.
     */
    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite'], true)
            && Schema::hasIndex('users', 'users_email_lower_unique')) {
            DB::statement('DROP INDEX users_email_lower_unique');
        }
    }
};
