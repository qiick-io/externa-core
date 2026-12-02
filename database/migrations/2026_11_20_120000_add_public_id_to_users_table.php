<?php

declare(strict_types=1);

use App\Services\Api\UserRelationColumnService;
use App\Services\Users\UserPublicIdBackfillService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive `users.public_id` UUID v7 for the public API (#827 step 2).
 *
 * Sequence (each DDL step is re-runnable after a crash; MySQL/MariaDB have no transactional
 * DDL; on SQLite the NOT NULL rebuild runs in one transaction and keeps the AUTOINCREMENT
 * high-water mark, see withSqliteRebuildSafety()):
 * 1. nullable uuid column;
 * 2. idempotent chunked backfill (`users:backfill-public-id`);
 * 3. unique index;
 * 4. NOT NULL.
 *
 * The bigint primary key stays. New users get `public_id` from `HasUuids` / `uniqueIds`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'public_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->uuid('public_id')->nullable()->after('id');
            });
            app(UserRelationColumnService::class)->forgetPublicIdColumnCache();
        }

        app(UserPublicIdBackfillService::class)->backfill();

        if (! Schema::hasIndex('users', 'users_public_id_unique')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->unique('public_id');
            });
        }

        // Re-runnable: only force NOT NULL when the column is still nullable.
        $publicIdColumn = collect(Schema::getColumns('users'))
            ->first(fn (array $column): bool => $column['name'] === 'public_id');

        if ($publicIdColumn !== null && ($publicIdColumn['nullable'] ?? false) === true) {
            $this->withSqliteRebuildSafety(function (): void {
                Schema::table('users', function (Blueprint $table): void {
                    $table->uuid('public_id')->nullable(false)->change();
                });
            });
        }
    }

    /**
     * SQLite has no ALTER COLUMN: `change()` copies `users` into a new table, drops the old
     * one and renames the copy. Run as separate statements, a write landing between the copy
     * and the drop is lost and an interruption can leave no `users` table; and the copy
     * restarts the AUTOINCREMENT counter at the highest surviving id, so the id of a
     * permanently deleted newest user would be given to the next new user, and every
     * reference without a foreign key (activity causers, sessions) would point at them (#876).
     *
     * So on SQLite the rebuild runs in one write transaction (other connections wait), and
     * `sqlite_sequence` for `users` is put back to max(previous high-water mark, max(id)).
     */
    private function withSqliteRebuildSafety(callable $rebuild): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $rebuild();

            return;
        }

        $connection = DB::connection();

        // Inside a transaction SQLite ignores `PRAGMA foreign_keys`, and DROP TABLE users
        // would then run ON DELETE actions (api_keys.owner_id SET NULL, cascades). So foreign
        // keys go off before the transaction, and are checked before it commits.
        $shouldRestoreForeignKeys = $connection->transactionLevel() === 0
            && (bool) $connection->scalar('PRAGMA foreign_keys');

        if ($shouldRestoreForeignKeys) {
            $connection->statement('PRAGMA foreign_keys = OFF');
        }

        try {
            $connection->transaction(function () use ($connection, $rebuild): void {
                $previousHighWaterMark = $this->usersAutoincrementHighWaterMark();

                $rebuild();

                $highWaterMark = max($previousHighWaterMark, (int) DB::table('users')->max('id'));

                if ($highWaterMark > 0) {
                    DB::table('sqlite_sequence')->where('name', 'users')->delete();
                    DB::table('sqlite_sequence')->insert(['name' => 'users', 'seq' => $highWaterMark]);
                }

                if ($connection->select('PRAGMA foreign_key_check') !== []) {
                    throw new RuntimeException('The users rebuild left rows that break a foreign key; nothing was changed.');
                }
            });
        } finally {
            if ($shouldRestoreForeignKeys) {
                $connection->statement('PRAGMA foreign_keys = ON');
            }
        }
    }

    private function usersAutoincrementHighWaterMark(): int
    {
        // sqlite_sequence only exists once an AUTOINCREMENT table has received a row.
        if (! DB::table('sqlite_master')->where('type', 'table')->where('name', 'sqlite_sequence')->exists()) {
            return 0;
        }

        return (int) DB::table('sqlite_sequence')->where('name', 'users')->value('seq');
    }

    public function down(): void
    {
        if (Schema::hasIndex('users', 'users_public_id_unique')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropUnique(['public_id']);
            });
        }

        if (Schema::hasColumn('users', 'public_id')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropColumn('public_id');
            });
            app(UserRelationColumnService::class)->forgetPublicIdColumnCache();
        }
    }
};
