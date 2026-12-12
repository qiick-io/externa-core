<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Managed MySQL (Laravel Cloud, DigitalOcean) runs with sql_require_primary_key, which refuses to
 * create or alter a table without a primary key. Three 1.5.x tables only had a unique index, so
 * their unique index becomes the primary key, on the same columns in the same order.
 *
 * Lossless: every column of those unique indexes is NOT NULL, so the unique index already proved
 * that no two rows share the key; no row is deduplicated or rewritten.
 *
 * taggables keeps its pivot shape (tag_id plus the taggable morph), as Laravel's morphToMany
 * expects, rather than gaining an id column that nothing reads.
 *
 * Each table changes in one atomic step, and every step checks the live schema first, so a run
 * stopped at any point is finished by the next one:
 * - MySQL / MariaDB: one ALTER adds the primary key and drops the unique index, so the table is
 *   never keyless and the foreign keys always keep an index that starts with their column. A
 *   generated invisible primary key (my_row_id, sql_generate_invisible_primary_key, the Azure
 *   default) is replaced too; its values stay in the invisible column under a unique index.
 * - PostgreSQL: one transaction per table instead of one for the whole migration, so a lock
 *   timeout keeps the tables already keyed.
 * - SQLite cannot add a primary key in place: the table is rebuilt as SQLite documents
 *   (https://www.sqlite.org/lang_altertable.html#otheralter), in one transaction that holds the
 *   write lock from the copy to the swap, with a row count and a foreign key check before commit.
 *
 * MySQL and PostgreSQL wait at most LOCK_WAIT_SECONDS for the table lock (an open transaction
 * that read the table holds it), then fail without changing that table, ready for a retry.
 *
 * Dated before the first pending migration that alters these tables, so a 1.5.x upgrade on such
 * a server keys them before anything else changes them. A fresh install never gets here with
 * work to do: the two create migrations declare the same primary key.
 */
return new class extends Migration
{
    /** Per-table atomicity is handled below; Laravel would wrap PostgreSQL in one long transaction. */
    public $withinTransaction = false;

    /** Upper bound on the wait for a table lock; public so tests can shorten it. */
    public int $lockWaitSeconds = 30;

    private const GENERATED_INVISIBLE_PRIMARY_KEY = 'my_row_id';

    private const REBUILD_TABLE_PREFIX = '__primary_key_rebuild_';

    /** @var array<string, list<string>> */
    private const PRIMARY_KEYS = [
        'user_group_user' => ['user_group_id', 'user_id'],
        'user_group_role' => ['user_group_id', 'role_id'],
        'taggables' => ['tag_id', 'taggable_id', 'taggable_type'],
    ];

    public function up(): void
    {
        $connection = DB::connection();

        foreach (self::PRIMARY_KEYS as $table => $columns) {
            match ($connection->getDriverName()) {
                'mysql', 'mariadb' => $this->keyMysqlTable($connection, $table, $columns),
                'pgsql' => $this->keyPostgresTable($connection, $table, $columns),
                'sqlite' => $this->rebuildSqliteTable($connection, $table, $columns),
                default => throw new RuntimeException("Unsupported database driver [{$connection->getDriverName()}]."),
            };
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the primary keys: managed MySQL refuses these tables without one. Restore a backup to return to the 1.5.x schema.');
    }

    /**
     * @param  list<string>  $columns
     */
    private function keyMysqlTable(Connection $connection, string $table, array $columns): void
    {
        $grammar = $connection->getQueryGrammar();
        $wrappedTable = $grammar->wrapTable($table);
        $primaryColumns = $this->primaryColumns($table);
        $isGeneratedInvisibleKey = $primaryColumns === [self::GENERATED_INVISIBLE_PRIMARY_KEY];
        $changes = [];

        if ($primaryColumns !== $columns) {
            if ($primaryColumns !== null && ! $isGeneratedInvisibleKey) {
                throw new RuntimeException("{$table} has an unexpected primary key on [".implode(', ', $primaryColumns).'].');
            }

            if ($isGeneratedInvisibleKey) {
                $changes[] = 'DROP PRIMARY KEY';
            }

            $changes[] = 'ADD PRIMARY KEY ('.$grammar->columnize($columns).')';

            if ($isGeneratedInvisibleKey) {
                $changes[] = 'ADD UNIQUE KEY '.$grammar->wrap("{$table}_my_row_id_unique").' ('.$grammar->wrap(self::GENERATED_INVISIBLE_PRIMARY_KEY).')';
                $changes[] = 'ALTER COLUMN '.$grammar->wrap(self::GENERATED_INVISIBLE_PRIMARY_KEY).' SET INVISIBLE';
            }
        }

        $uniqueIndex = $this->uniqueIndexName($table, $columns);

        if ($uniqueIndex !== null) {
            $changes[] = 'DROP INDEX '.$grammar->wrap($uniqueIndex);
        }

        if ($changes === []) {
            return;
        }

        $previousLockWait = (int) $connection->scalar('SELECT @@SESSION.lock_wait_timeout');
        $connection->statement('SET SESSION lock_wait_timeout = '.$this->lockWaitSeconds);

        try {
            if ($isGeneratedInvisibleKey) {
                // MySQL refuses to drop a generated invisible primary key while its column stays
                // (error 4111), so the column first becomes an ordinary one; repeating this is harmless.
                $connection->statement("ALTER TABLE {$wrappedTable} ALTER COLUMN ".$grammar->wrap(self::GENERATED_INVISIBLE_PRIMARY_KEY).' SET VISIBLE');
            }

            $connection->statement("ALTER TABLE {$wrappedTable} ".implode(', ', $changes));
        } finally {
            $connection->statement('SET SESSION lock_wait_timeout = '.$previousLockWait);
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function keyPostgresTable(Connection $connection, string $table, array $columns): void
    {
        $connection->transaction(function () use ($connection, $table, $columns): void {
            $connection->statement("SET LOCAL lock_timeout = '{$this->lockWaitSeconds}s'");
            $grammar = $connection->getQueryGrammar();
            $wrappedTable = $grammar->wrapTable($table);
            $primaryColumns = $this->primaryColumns($table);

            if ($primaryColumns !== null && $primaryColumns !== $columns) {
                throw new RuntimeException("{$table} has an unexpected primary key on [".implode(', ', $primaryColumns).'].');
            }

            if ($primaryColumns === null) {
                $connection->statement("ALTER TABLE {$wrappedTable} ADD PRIMARY KEY (".$grammar->columnize($columns).')');
            }

            $uniqueIndex = $this->uniqueIndexName($table, $columns);

            if ($uniqueIndex === null) {
                return;
            }

            $isConstraint = $connection->scalar('SELECT COUNT(*) FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass', [$uniqueIndex, $table]) > 0;
            $connection->statement($isConstraint
                ? "ALTER TABLE {$wrappedTable} DROP CONSTRAINT ".$grammar->wrap($uniqueIndex)
                : 'DROP INDEX '.$grammar->wrap($uniqueIndex));
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function rebuildSqliteTable(Connection $connection, string $table, array $columns): void
    {
        // The rebuild commits as a whole, so a keyed table is a finished one.
        if ($this->primaryColumns($table) === $columns) {
            return;
        }

        // SQLite ignores this pragma inside a transaction, so it is set around it and restored.
        $wereForeignKeysOn = (bool) $connection->scalar('PRAGMA foreign_keys');
        $connection->statement('PRAGMA foreign_keys = OFF');

        try {
            $connection->transaction(fn () => $this->rebuildSqliteTableInTransaction($connection, $table, $columns));
        } finally {
            $connection->statement('PRAGMA foreign_keys = '.($wereForeignKeysOn ? 'ON' : 'OFF'));
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function rebuildSqliteTableInTransaction(Connection $connection, string $table, array $columns): void
    {
        $grammar = $connection->getQueryGrammar();
        $rebuildTable = self::REBUILD_TABLE_PREFIX.$table;
        $definition = (string) $connection->scalar("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
        $uniqueIndex = $this->uniqueIndexName($table, $columns);
        $columnList = $grammar->columnize(array_column($connection->select('SELECT name FROM pragma_table_info(?)', [$table]), 'name'));

        // This table's indexes, and every trigger and view: dropping the table invalidates any that
        // read it, and SQLite checks them all when the rebuilt table takes the name. Recreated from
        // their own SQL, in creation order, so partial or descending indexes keep their meaning.
        $dependents = collect($connection->select(
            "SELECT type, name, sql FROM sqlite_master WHERE sql IS NOT NULL AND ((type = 'index' AND tbl_name = ?) OR type IN ('trigger', 'view')) ORDER BY rowid",
            [$table],
        ))->reject(fn (object $dependent): bool => $dependent->type === 'index' && $dependent->name === $uniqueIndex);

        $rebuildDefinition = preg_replace('/^CREATE TABLE\s+(["`]?)'.preg_quote($table, '/').'\1(?=\s*\()/i', 'CREATE TABLE '.$grammar->wrapTable($rebuildTable), $definition, 1, $replacements);

        if ($replacements !== 1 || ! str_ends_with(rtrim((string) $rebuildDefinition), ')')) {
            throw new RuntimeException("Cannot rebuild {$table} from its definition: {$definition}");
        }

        foreach ($dependents->whereIn('type', ['trigger', 'view']) as $dependent) {
            $connection->statement('DROP '.strtoupper($dependent->type).' '.$grammar->wrap($dependent->name));
        }

        $connection->statement(substr(rtrim((string) $rebuildDefinition), 0, -1).', PRIMARY KEY ('.$grammar->columnize($columns).'))');
        $connection->statement('INSERT INTO '.$grammar->wrapTable($rebuildTable)." ({$columnList}) SELECT {$columnList} FROM ".$grammar->wrapTable($table));

        $originalRows = (int) $connection->scalar('SELECT COUNT(*) FROM '.$grammar->wrapTable($table));
        $copiedRows = (int) $connection->scalar('SELECT COUNT(*) FROM '.$grammar->wrapTable($rebuildTable));

        if ($copiedRows !== $originalRows) {
            throw new RuntimeException("{$table}: copied {$copiedRows} of {$originalRows} rows.");
        }

        $connection->statement('DROP TABLE '.$grammar->wrapTable($table));
        $connection->statement('ALTER TABLE '.$grammar->wrapTable($rebuildTable).' RENAME TO '.$grammar->wrapTable($table));

        foreach ($dependents as $dependent) {
            $connection->statement($dependent->sql);
        }

        $violations = $connection->select('SELECT * FROM pragma_foreign_key_check(?)', [$table]);

        if ($violations !== []) {
            throw new RuntimeException("{$table}: ".count($violations).' row(s) break a foreign key after the rebuild.');
        }
    }

    /**
     * @return list<string>|null
     */
    private function primaryColumns(string $table): ?array
    {
        return collect(Schema::getIndexes($table))->firstWhere('primary', true)['columns'] ?? null;
    }

    /**
     * @param  list<string>  $columns
     */
    private function uniqueIndexName(string $table, array $columns): ?string
    {
        return collect(Schema::getIndexes($table))
            ->first(fn (array $index): bool => $index['unique'] && ! $index['primary'] && $index['columns'] === $columns)['name'] ?? null;
    }
};
