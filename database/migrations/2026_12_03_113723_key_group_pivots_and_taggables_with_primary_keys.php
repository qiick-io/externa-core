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
 * that no two rows share the key; no row is deduplicated or rewritten. taggables keeps its pivot
 * shape (tag_id plus the taggable morph), as Laravel's morphToMany expects, rather than gaining
 * an id column that nothing reads.
 *
 * Only Externa's own schema for these tables is converted. Before changing anything it checks
 * all three: a custom index, a trigger or a view on one of them stops the migration with what to
 * remove, and nothing changes. A MySQL table that already has a generated invisible primary key
 * (my_row_id, sql_generate_invisible_primary_key) already satisfies sql_require_primary_key and
 * is left as it is.
 *
 * Each table then changes in one atomic step, and every step reads the live schema first, so a
 * run stopped at any point is finished by the next one:
 * - MySQL / MariaDB: one ALTER adds the primary key and drops the unique index, so the table is
 *   never keyless and the foreign keys always keep an index that starts with their column.
 * - PostgreSQL: one transaction per table, so a lock timeout keeps the tables already keyed.
 * - SQLite cannot add a primary key in place: the table is rebuilt as SQLite documents
 *   (https://www.sqlite.org/lang_altertable.html#otheralter) in one transaction, with foreign
 *   keys off around it, the rowid kept, a row count and a foreign key check before commit.
 *
 * It refuses to run inside an open transaction: SQLite cannot turn foreign keys off there, and
 * dropping the old table would then cascade into child rows.
 *
 * MySQL and PostgreSQL wait at most $lockWaitSeconds for the table lock (an open transaction that
 * read the table holds it), then fail without changing that table, ready for a retry.
 *
 * Dated before the first pending migration that alters these tables, so a 1.5.x upgrade on such
 * a server keys them before anything else changes them. A fresh install has nothing to do: the
 * two create migrations declare the same primary key.
 */
return new class extends Migration
{
    /** Each table is changed atomically below; it must not run inside an outer transaction. */
    public $withinTransaction = false;

    /** Upper bound on the wait for a table lock on MySQL and PostgreSQL; public so tests can shorten it. */
    public int $lockWaitSeconds = 30;

    private const GENERATED_INVISIBLE_PRIMARY_KEY = 'my_row_id';

    private const REBUILD_TABLE_PREFIX = '__primary_key_rebuild_';

    /** @var array<string, list<string>> */
    private const PRIMARY_KEYS = [
        'user_group_user' => ['user_group_id', 'user_id'],
        'user_group_role' => ['user_group_id', 'role_id'],
        'taggables' => ['tag_id', 'taggable_id', 'taggable_type'],
    ];

    /**
     * The non-unique indexes Externa itself puts on these tables, by name: the 1.5.x create
     * migrations, the 2026_12_03 access migrations, and the indexes MySQL adds for foreign keys.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const STOCK_INDEXES = [
        'user_group_user' => [
            'user_group_user_user_id_foreign' => ['user_id'],
            'user_group_user_user_id_index' => ['user_id'],
            'user_group_user_expires_at_index' => ['expires_at'],
            'user_group_user_granted_by_foreign' => ['granted_by'],
            'user_group_user_granted_by_index' => ['granted_by'],
        ],
        'user_group_role' => [
            'user_group_role_role_id_foreign' => ['role_id'],
            'user_group_role_role_id_index' => ['role_id'],
        ],
        'taggables' => [
            'taggables_taggable_type_taggable_id_index' => ['taggable_type', 'taggable_id'],
        ],
    ];

    public function up(): void
    {
        $connection = DB::connection();

        if ($connection->transactionLevel() !== 0) {
            throw new RuntimeException('Run this migration outside an open database transaction: it changes each table in its own atomic step.');
        }

        $this->withGeneratedKeysVisible($connection, function () use ($connection): void {
            $tables = collect(self::PRIMARY_KEYS)
                ->filter(fn (array $columns, string $table): bool => $this->needsKey($table, $columns));
            $customisations = $tables->keys()->flatMap(fn (string $table): array => $this->customisations($connection, $table));

            if ($customisations->isNotEmpty()) {
                throw new RuntimeException(
                    "Nothing was changed. These tables only take a primary key in Externa's own schema; remove or move the following, then run the migration again:\n- "
                    .$customisations->implode("\n- "),
                );
            }

            foreach ($tables as $table => $columns) {
                match ($connection->getDriverName()) {
                    'mysql', 'mariadb' => $this->keyMysqlTable($connection, $table, $columns),
                    'pgsql' => $this->keyPostgresTable($connection, $table, $columns),
                    'sqlite' => $this->rebuildSqliteTable($connection, $table, $columns),
                    default => throw new RuntimeException("Unsupported database driver [{$connection->getDriverName()}]."),
                };
            }
        });
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the primary keys: managed MySQL refuses these tables without one. Restore a backup to return to the 1.5.x schema.');
    }

    /**
     * False when the table is keyed, by this migration or by MySQL's generated invisible key.
     *
     * @param  list<string>  $columns
     */
    private function needsKey(string $table, array $columns): bool
    {
        $primaryColumns = $this->primaryColumns($table);

        if ($primaryColumns === [self::GENERATED_INVISIBLE_PRIMARY_KEY]) {
            return false;
        }

        if ($primaryColumns !== null && $primaryColumns !== $columns) {
            throw new RuntimeException("Nothing was changed. {$table} has an unexpected primary key on [".implode(', ', $primaryColumns).'].');
        }

        return $primaryColumns === null || $this->legacyUniqueIndex($table, $columns) !== null;
    }

    /**
     * What is not Externa's own schema on the table: other indexes, triggers, views that read it.
     *
     * @return list<string>
     */
    private function customisations(Connection $connection, string $table): array
    {
        $legacyUnique = $this->legacyUniqueIndexName($table, self::PRIMARY_KEYS[$table]);
        $found = [];

        foreach (Schema::getIndexes($table) as $index) {
            $isStock = $index['primary']
                || ($index['unique'] && $index['name'] === $legacyUnique && $index['columns'] === self::PRIMARY_KEYS[$table])
                || (! $index['unique'] && (self::STOCK_INDEXES[$table][$index['name']] ?? null) === $index['columns']);

            if (! $isStock) {
                $found[] = ($index['unique'] ? 'unique ' : '')."index {$index['name']} on {$table} (".implode(', ', $index['columns']).')';
            }
        }

        foreach ($this->triggerNames($connection, $table) as $trigger) {
            $found[] = "trigger {$trigger} on {$table}";
        }

        foreach (Schema::getViews(Schema::getCurrentSchemaListing()) as $view) {
            if (preg_match('/\b'.preg_quote($table, '/').'\b/i', (string) $view['definition']) === 1) {
                $found[] = "view {$view['name']}, which reads {$table}";
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function triggerNames(Connection $connection, string $table): array
    {
        $rows = match ($connection->getDriverName()) {
            'sqlite' => $connection->select("SELECT name FROM sqlite_master WHERE type = 'trigger' AND tbl_name = ?", [$table]),
            'pgsql' => $connection->select('SELECT DISTINCT trigger_name AS name FROM information_schema.triggers WHERE event_object_schema = current_schema() AND event_object_table = ?', [$table]),
            default => $connection->select('SELECT trigger_name AS name FROM information_schema.triggers WHERE event_object_schema = DATABASE() AND event_object_table = ?', [$table]),
        };

        return array_map(fn (object $row): string => (string) $row->name, $rows);
    }

    /**
     * MySQL can hide generated invisible primary keys from information_schema
     * (show_gipk_in_create_table_and_information_schema); they are shown while the schema is read.
     */
    private function withGeneratedKeysVisible(Connection $connection, Closure $callback): void
    {
        $isHidingSetting = $connection->getDriverName() === 'mysql'
            && $connection->select("SHOW VARIABLES LIKE 'show_gipk_in_create_table_and_information_schema'") !== [];

        if (! $isHidingSetting) {
            $callback();

            return;
        }

        $previous = (string) $connection->scalar('SELECT @@SESSION.show_gipk_in_create_table_and_information_schema');
        $connection->statement('SET SESSION show_gipk_in_create_table_and_information_schema = ON');

        try {
            $callback();
        } finally {
            $connection->statement('SET SESSION show_gipk_in_create_table_and_information_schema = '.($previous === '1' ? 'ON' : 'OFF'));
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function keyMysqlTable(Connection $connection, string $table, array $columns): void
    {
        $grammar = $connection->getQueryGrammar();
        $changes = [];

        if ($this->primaryColumns($table) === null) {
            $changes[] = 'ADD PRIMARY KEY ('.$grammar->columnize($columns).')';
        }

        $legacyUnique = $this->legacyUniqueIndex($table, $columns);

        if ($legacyUnique !== null) {
            $changes[] = 'DROP INDEX '.$grammar->wrap($legacyUnique);
        }

        $previousLockWait = (int) $connection->scalar('SELECT @@SESSION.lock_wait_timeout');
        $connection->statement('SET SESSION lock_wait_timeout = '.$this->lockWaitSeconds);

        try {
            $connection->statement('ALTER TABLE '.$grammar->wrapTable($table).' '.implode(', ', $changes));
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

            if ($this->primaryColumns($table) === null) {
                $connection->statement("ALTER TABLE {$wrappedTable} ADD PRIMARY KEY (".$grammar->columnize($columns).')');
            }

            $legacyUnique = $this->legacyUniqueIndex($table, $columns);

            if ($legacyUnique === null) {
                return;
            }

            $isConstraint = $connection->scalar('SELECT COUNT(*) FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass', [$legacyUnique, $table]) > 0;
            $connection->statement($isConstraint
                ? "ALTER TABLE {$wrappedTable} DROP CONSTRAINT ".$grammar->wrap($legacyUnique)
                : 'DROP INDEX '.$grammar->wrap($legacyUnique));
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function rebuildSqliteTable(Connection $connection, string $table, array $columns): void
    {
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
        $wrappedTable = $grammar->wrapTable($table);
        $rebuildTable = $grammar->wrapTable(self::REBUILD_TABLE_PREFIX.$table);
        $definition = (string) $connection->scalar("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
        $legacyUnique = $this->legacyUniqueIndex($table, $columns);
        $columnList = $grammar->columnize(array_column($connection->select('SELECT name FROM pragma_table_info(?)', [$table]), 'name'));
        // The stock indexes but the replaced unique one, recreated from their own SQL.
        $indexDefinitions = collect($connection->select("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL ORDER BY rowid", [$table]))
            ->reject(fn (object $index): bool => $index->name === $legacyUnique)
            ->pluck('sql');

        $rebuildDefinition = preg_replace('/^CREATE TABLE\s+(["`]?)'.preg_quote($table, '/').'\1(?=\s*\()/i', "CREATE TABLE {$rebuildTable}", $definition, 1, $replacements);

        if ($replacements !== 1 || ! str_ends_with(rtrim((string) $rebuildDefinition), ')')) {
            throw new RuntimeException("Cannot rebuild {$table} from its definition: {$definition}");
        }

        $connection->statement(substr(rtrim((string) $rebuildDefinition), 0, -1).', PRIMARY KEY ('.$grammar->columnize($columns).'))');
        $connection->statement("INSERT INTO {$rebuildTable} (rowid, {$columnList}) SELECT rowid, {$columnList} FROM {$wrappedTable}");

        $originalRows = (int) $connection->scalar("SELECT COUNT(*) FROM {$wrappedTable}");
        $copiedRows = (int) $connection->scalar("SELECT COUNT(*) FROM {$rebuildTable}");

        if ($copiedRows !== $originalRows) {
            throw new RuntimeException("{$table}: copied {$copiedRows} of {$originalRows} rows.");
        }

        $connection->statement("DROP TABLE {$wrappedTable}");
        $connection->statement("ALTER TABLE {$rebuildTable} RENAME TO {$wrappedTable}");

        foreach ($indexDefinitions as $indexDefinition) {
            $connection->statement($indexDefinition);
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
     * The released unique index, by its Laravel name and columns; null once dropped.
     *
     * @param  list<string>  $columns
     */
    private function legacyUniqueIndex(string $table, array $columns): ?string
    {
        $name = $this->legacyUniqueIndexName($table, $columns);

        return collect(Schema::getIndexes($table))
            ->contains(fn (array $index): bool => $index['unique'] && ! $index['primary'] && $index['name'] === $name && $index['columns'] === $columns)
            ? $name
            : null;
    }

    /**
     * @param  list<string>  $columns
     */
    private function legacyUniqueIndexName(string $table, array $columns): string
    {
        return strtolower($table.'_'.implode('_', $columns).'_unique');
    }
};
