<?php

declare(strict_types=1);

use App\Services\Users\UserEmailNormalisationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Users standard (`.qiick/standards/users.md`) on a released schema: one account per
 * email whatever its case, and dateTime date columns.
 *
 * 1. Stops before any change when two accounts share an email once case and spaces
 *    are ignored, naming them by id; the operator resolves them and runs it again.
 * 2. Rewrites stored emails to lower-case, trimmed (no account is merged or removed).
 * 3. Adds the engine's case-insensitive uniqueness: a lower(email) unique index on
 *    PostgreSQL, the NOCASE collation on SQLite; MySQL and MariaDB already compare
 *    through the connection's `_ci` collation.
 * 4. MySQL and MariaDB: the TIMESTAMP date columns become DATETIME. MySQL converts each
 *    value through the session time zone the app reads it with, so every value the
 *    app reads stays the same. PostgreSQL and SQLite store both types alike.
 *
 * Every step is re-runnable.
 */
return new class extends Migration
{
    public function up(): void
    {
        $emailNormalisation = app(UserEmailNormalisationService::class);
        $emailNormalisation->assertNoCaseDuplicates();
        $emailNormalisation->normaliseStoredEmails();

        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql' && ! Schema::hasIndex('users', 'users_email_lower_unique')) {
            DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (lower(email))');
        }

        if ($driver === 'sqlite') {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('email')->collation('nocase')->change();
            });
        }

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dateTime('email_verified_at')->nullable()->change();
                $table->dateTime('two_factor_confirmed_at')->nullable()->change();
                $table->dateTime('created_at')->nullable()->change();
                $table->dateTime('updated_at')->nullable()->change();
                $table->dateTime('deleted_at')->nullable()->change();
            });
        }
    }

    /**
     * Removes the case-insensitive constraint. Emails stay lower-case (their original case
     * is not kept, and the previous release reads them the same) and MySQL date columns
     * stay DATETIME (the previous release reads DATETIME and TIMESTAMP alike).
     */
    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql' && Schema::hasIndex('users', 'users_email_lower_unique')) {
            DB::statement('DROP INDEX users_email_lower_unique');
        }

        if ($driver === 'sqlite') {
            Schema::table('users', function (Blueprint $table): void {
                $table->string('email')->collation('binary')->change();
            });
        }
    }
};
