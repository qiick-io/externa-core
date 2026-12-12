<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ReleaseSchema;
use Tests\Support\ReleaseUpgradeFixtures;

/**
 * 2026_12_03_113723 on a populated release schema, engine by engine: what it must keep, and what
 * a stopped run, a concurrent writer, a generated invisible primary key or a held table lock
 * must not break. Runs with tests/Upgrade on the configured database.
 */
const PIVOT_KEYS_MIGRATION = '2026_12_03_113723_key_group_pivots_and_taggables_with_primary_keys';

const PIVOT_KEYS = [
    'user_group_user' => ['user_group_id', 'user_id'],
    'user_group_role' => ['user_group_id', 'role_id'],
    'taggables' => ['tag_id', 'taggable_id', 'taggable_type'],
];

const PIVOT_KEYS_MORPH_INDEX = 'taggables_taggable_type_taggable_id_index';

function pivotKeysMigration(): object
{
    return require database_path('migrations/'.PIVOT_KEYS_MIGRATION.'.php');
}

function pivotKeysPopulatedRelease(): void
{
    ReleaseSchema::migrateFresh(ReleaseSchema::lastTag());
    ReleaseUpgradeFixtures::seedKeylessPivots();
}

/**
 * @return array{primary: list<string>|null, hasUnique: bool}
 */
function pivotKeysState(string $table): array
{
    $indexes = collect(Schema::getIndexes($table));

    return [
        'primary' => $indexes->firstWhere('primary', true)['columns'] ?? null,
        'hasUnique' => $indexes->contains(fn (array $index): bool => $index['unique'] && ! $index['primary'] && $index['columns'] === PIVOT_KEYS[$table]),
    ];
}

function expectPivotsKeyed(): void
{
    foreach (PIVOT_KEYS as $table => $columns) {
        expect(pivotKeysState($table))->toBe(['primary' => $columns, 'hasUnique' => false], $table);
    }

    expect(Schema::hasIndex('taggables', PIVOT_KEYS_MORPH_INDEX))->toBeTrue();
}

/**
 * @return array<string, list<string>>
 */
function pivotKeysRows(): array
{
    return collect(PIVOT_KEYS)
        ->map(fn (array $columns, string $table): array => DB::table($table)->get()
            ->map(fn (object $row): string => (string) json_encode((array) $row))
            ->sort()
            ->values()
            ->all())
        ->all();
}

/**
 * Every index (by its full definition, so order, direction and predicates count), foreign key
 * (both actions), trigger and view around the three tables, except their primary key and the
 * unique index the migration replaces.
 *
 * @return array<string, mixed>
 */
function pivotKeysDependents(): array
{
    $replaced = collect(PIVOT_KEYS)->flatMap(fn (array $columns, string $table): array => collect(Schema::getIndexes($table))
        ->filter(fn (array $index): bool => $index['primary'] || ($index['unique'] && $index['columns'] === $columns))
        ->pluck('name')
        ->all())->all();
    $tables = array_keys(PIVOT_KEYS);
    $tableList = implode(', ', array_fill(0, count($tables), '?'));

    $definitions = match (DB::getDriverName()) {
        'sqlite' => DB::select("SELECT name, sql AS definition FROM sqlite_master WHERE sql IS NOT NULL AND type <> 'table' AND (tbl_name IN ({$tableList}) OR type IN ('trigger', 'view'))", $tables),
        'pgsql' => [
            ...DB::select("SELECT indexname AS name, indexdef AS definition FROM pg_indexes WHERE schemaname = current_schema() AND tablename IN ({$tableList})", $tables),
            ...DB::select('SELECT viewname AS name, definition FROM pg_views WHERE schemaname = current_schema()'),
        ],
        default => [
            ...DB::select("SELECT index_name AS name, GROUP_CONCAT(CONCAT_WS(' ', table_name, non_unique, column_name, COALESCE(collation, ''), COALESCE(sub_part, '')) ORDER BY seq_in_index) AS definition FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name IN ({$tableList}) GROUP BY table_name, index_name", $tables),
            ...DB::select('SELECT table_name AS name, view_definition AS definition FROM information_schema.views WHERE table_schema = DATABASE()'),
        ],
    };

    return [
        // MySQL reports the primary index as PRIMARY, Laravel as primary.
        'definitions' => collect($definitions)
            ->reject(fn (object $row): bool => in_array(strtolower($row->name), array_map(strtolower(...), $replaced), true))
            ->mapWithKeys(fn (object $row): array => [$row->name => $row->definition])
            ->sortKeys()
            ->all(),
        'foreignKeys' => collect($tables)->mapWithKeys(fn (string $table): array => [$table => Schema::getForeignKeys($table)])->all(),
    ];
}

/**
 * Throws once, right after the first statement matching the pattern has run.
 */
function pivotKeysInterruptAfter(string $pattern): void
{
    $isArmed = true;

    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$isArmed, $pattern): void {
        if ($isArmed && preg_match($pattern, $query->sql) === 1) {
            $isArmed = false;

            throw new RuntimeException('Interrupted for the test.');
        }
    });
}

test('it keys the three tables and keeps their rows, rowids, stock indexes and foreign keys', function () {
    pivotKeysPopulatedRelease();
    $isSqlite = DB::getDriverName() === 'sqlite';

    if ($isSqlite) {
        // A hole in the rowid sequence: the rebuild must not renumber the rows after it.
        DB::table('taggables')->where('taggable_type', 'App\\Models\\File')->delete();
        DB::table('taggables')->insert(['tag_id' => DB::table('tags')->value('id'), 'taggable_id' => 8, 'taggable_type' => 'App\\Models\\File']);
        $rowids = DB::table('taggables')->orderBy('rowid')->get(['rowid', 'taggable_id', 'taggable_type'])->all();
    }

    $rows = pivotKeysRows();
    $dependents = pivotKeysDependents();

    ReleaseSchema::requiringPrimaryKeys(fn () => pivotKeysMigration()->up());

    expectPivotsKeyed();
    expect(pivotKeysRows())->toBe($rows)
        ->and(pivotKeysDependents())->toBe($dependents);

    if ($isSqlite) {
        expect(DB::scalar('PRAGMA foreign_keys'))->toBe(1)
            ->and(DB::table('taggables')->orderBy('rowid')->get(['rowid', 'taggable_id', 'taggable_type'])->all())->toEqual($rowids);
    }

    // A second run finds nothing to do.
    ReleaseSchema::requiringPrimaryKeys(fn () => pivotKeysMigration()->up());
    expectPivotsKeyed();
    expect(pivotKeysDependents())->toBe($dependents);
});

test('it refuses custom schema on the tables and changes nothing', function (string $customisation, Closure $customise, ?string $onlyOnDriver = null) {
    if ($onlyOnDriver !== null && DB::getDriverName() !== $onlyOnDriver) {
        $this->markTestSkipped("Only {$onlyOnDriver} needs this check.");
    }

    pivotKeysPopulatedRelease();
    $customise();
    $rows = pivotKeysRows();

    expect(fn () => ReleaseSchema::requiringPrimaryKeys(fn () => pivotKeysMigration()->up()))
        ->toThrow(RuntimeException::class, $customisation);

    foreach (array_keys(PIVOT_KEYS) as $table) {
        expect(pivotKeysState($table))->toBe(['primary' => null, 'hasUnique' => true], $table);
    }

    expect(pivotKeysRows())->toBe($rows);
})->with([
    'an extra unique index' => [
        'unique index taggables_custom on taggables (tag_id, taggable_id, taggable_type)',
        fn () => DB::statement('CREATE UNIQUE INDEX taggables_custom ON taggables (tag_id, taggable_id, taggable_type)'),
    ],
    'the released unique index name with a custom definition' => [
        'unique index taggables_tag_id_taggable_id_taggable_type_unique on taggables',
        fn () => match (DB::getDriverName()) {
            'sqlite' => [
                DB::statement('DROP INDEX taggables_tag_id_taggable_id_taggable_type_unique'),
                DB::statement('CREATE UNIQUE INDEX taggables_tag_id_taggable_id_taggable_type_unique ON taggables (tag_id, taggable_id, taggable_type COLLATE NOCASE) WHERE tag_id = 1'),
            ],
            'pgsql' => [
                DB::statement('ALTER TABLE taggables DROP CONSTRAINT taggables_tag_id_taggable_id_taggable_type_unique'),
                DB::statement('CREATE UNIQUE INDEX taggables_tag_id_taggable_id_taggable_type_unique ON taggables (tag_id, taggable_id, taggable_type) WHERE tag_id = 1'),
            ],
            // No partial indexes on MySQL: a descending key part changes the definition instead.
            default => DB::statement('ALTER TABLE taggables DROP INDEX taggables_tag_id_taggable_id_taggable_type_unique, ADD UNIQUE INDEX taggables_tag_id_taggable_id_taggable_type_unique (tag_id, taggable_id, taggable_type DESC)'),
        },
    ],
    'a trigger on another table that writes to taggables' => [
        'trigger tags_cleanup_probe on tags, which references taggables',
        fn () => DB::statement('CREATE TRIGGER tags_cleanup_probe AFTER DELETE ON tags BEGIN DELETE FROM taggables WHERE tag_id = OLD.id; END'),
        'sqlite',
    ],
    'a trigger' => [
        'trigger taggables_audit_probe on taggables',
        fn () => match (DB::getDriverName()) {
            'sqlite' => DB::statement('CREATE TRIGGER taggables_audit_probe AFTER INSERT ON taggables BEGIN SELECT 1; END'),
            'pgsql' => [
                DB::statement('CREATE OR REPLACE FUNCTION taggables_audit_probe() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RETURN NEW; END $$'),
                DB::statement('CREATE TRIGGER taggables_audit_probe AFTER INSERT ON taggables FOR EACH ROW EXECUTE FUNCTION taggables_audit_probe()'),
            ],
            default => DB::statement('CREATE TRIGGER taggables_audit_probe AFTER INSERT ON taggables FOR EACH ROW SET @taggables_audit_probe = 1'),
        },
    ],
    'a view' => [
        'view taggable_uses_probe, which reads taggables',
        fn () => DB::statement('CREATE VIEW taggable_uses_probe AS SELECT tag_id, COUNT(*) AS uses FROM taggables GROUP BY tag_id'),
    ],
]);

test('it refuses a transaction begun on the PDO itself and leaves the caller its rollback', function () {
    pivotKeysPopulatedRelease();
    $rows = pivotKeysRows();
    $pdo = DB::connection()->getPdo();
    $pdo->beginTransaction();
    DB::table('taggables')->where('taggable_type', 'App\\Models\\File')->delete();

    try {
        expect(DB::transactionLevel())->toBe(0)
            ->and(fn () => pivotKeysMigration()->up())->toThrow(RuntimeException::class, 'outside an open database transaction');
    } finally {
        // MySQL would have committed the delete at its first ALTER; the caller can still undo it.
        expect($pdo->rollBack())->toBeTrue();
    }

    expect(pivotKeysRows())->toBe($rows);

    foreach (array_keys(PIVOT_KEYS) as $table) {
        expect(pivotKeysState($table))->toBe(['primary' => null, 'hasUnique' => true], $table);
    }
});

test('it refuses to run inside an open transaction and changes nothing', function () {
    pivotKeysPopulatedRelease();

    DB::beginTransaction();

    try {
        expect(fn () => pivotKeysMigration()->up())
            ->toThrow(RuntimeException::class, 'outside an open database transaction');
    } finally {
        DB::rollBack();
    }

    foreach (array_keys(PIVOT_KEYS) as $table) {
        expect(pivotKeysState($table))->toBe(['primary' => null, 'hasUnique' => true], $table);
    }
});

test('a run stopped after it touched a table leaves it whole, and the next run finishes', function () {
    pivotKeysPopulatedRelease();
    $rows = pivotKeysRows();

    // taggables, the last table: on SQLite right after the rebuilt table took the name (its
    // indexes not yet recreated), on MySQL and PostgreSQL right after the ALTER.
    pivotKeysInterruptAfter('/RENAME TO "taggables"|ALTER TABLE [`"]taggables[`"] ADD PRIMARY KEY/i');

    expect(fn () => ReleaseSchema::requiringPrimaryKeys(fn () => pivotKeysMigration()->up()))
        ->toThrow(RuntimeException::class, 'Interrupted for the test.');

    // Each table is either untouched or finished, never in between.
    foreach (PIVOT_KEYS as $table => $columns) {
        expect(pivotKeysState($table))->toBeIn([
            ['primary' => null, 'hasUnique' => true],
            ['primary' => $columns, 'hasUnique' => false],
        ], $table);
    }

    expect(Schema::hasIndex('taggables', PIVOT_KEYS_MORPH_INDEX))->toBeTrue()
        ->and(pivotKeysRows())->toBe($rows);

    if (DB::getDriverName() === 'sqlite') {
        expect(DB::scalar('PRAGMA foreign_keys'))->toBe(1)
            ->and(DB::table('sqlite_master')->where('name', 'like', '__primary_key_rebuild_%')->count())->toBe(0);
    }

    ReleaseSchema::requiringPrimaryKeys(fn () => pivotKeysMigration()->up());

    expectPivotsKeyed();
    expect(pivotKeysRows())->toBe($rows);
});

test('it drops the unique index left beside a primary key by a run that stopped in between', function () {
    if (DB::getDriverName() === 'sqlite') {
        $this->markTestSkipped('SQLite adds the key by a rebuild that commits as a whole.');
    }

    pivotKeysPopulatedRelease();
    DB::statement('ALTER TABLE user_group_user ADD PRIMARY KEY (user_group_id, user_id)');
    $rows = pivotKeysRows();

    ReleaseSchema::requiringPrimaryKeys(fn () => pivotKeysMigration()->up());

    expectPivotsKeyed();
    expect(pivotKeysRows())->toBe($rows);
});

test('on SQLite no other connection can write between the copy and the swap', function () {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('The table rebuild is SQLite only.');
    }

    $previousConnection = DB::getDefaultConnection();
    $databaseFile = sys_get_temp_dir().'/externa-pivot-keys-'.bin2hex(random_bytes(4)).'.sqlite';
    touch($databaseFile);
    config(['database.connections.pivot_keys_file' => [...config('database.connections.sqlite'), 'database' => $databaseFile]]);
    DB::setDefaultConnection('pivot_keys_file');

    try {
        pivotKeysPopulatedRelease();
        $tagId = (int) DB::table('tags')->value('id');
        $writer = new PDO("sqlite:{$databaseFile}", options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 0]);
        $refusal = null;

        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($writer, $tagId, &$refusal): void {
            if ($refusal === null && str_starts_with($query->sql, 'INSERT INTO "__primary_key_rebuild_taggables"')) {
                try {
                    $writer->exec("INSERT INTO taggables (tag_id, taggable_id, taggable_type) VALUES ({$tagId}, 99, 'App\\Models\\File')");
                    $refusal = 'accepted';
                } catch (PDOException $exception) {
                    $refusal = $exception->getMessage();
                }
            }
        });

        pivotKeysMigration()->up();

        expect($refusal)->toContain('database is locked');

        // Once the rebuild committed, the same write lands in the keyed table.
        $writer->exec("INSERT INTO taggables (tag_id, taggable_id, taggable_type) VALUES ({$tagId}, 99, 'App\\Models\\File')");
        expect(DB::table('taggables')->where('taggable_id', 99)->count())->toBe(1);
        expectPivotsKeyed();
    } finally {
        DB::setDefaultConnection($previousConnection);
        DB::purge('pivot_keys_file');
        File::delete($databaseFile);
    }
});

test('on MySQL it leaves tables with a generated invisible primary key as they are', function (string $metadata) {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Generated invisible primary keys are MySQL only.');
    }

    // As on Azure Database for MySQL, which generates them by default.
    ReleaseSchema::withMysqlSession(['sql_generate_invisible_primary_key' => 'ON'], pivotKeysPopulatedRelease(...));
    $rows = pivotKeysRows();

    ReleaseSchema::withMysqlSession(
        ['sql_require_primary_key' => 'ON', 'show_gipk_in_create_table_and_information_schema' => $metadata],
        fn () => pivotKeysMigration()->up(),
    );

    foreach (array_keys(PIVOT_KEYS) as $table) {
        expect(pivotKeysState($table))->toBe(['primary' => ['my_row_id'], 'hasUnique' => true], $table);
    }

    expect(pivotKeysRows())->toBe($rows);
})->with(['generated key shown' => 'ON', 'generated key hidden from information_schema' => 'OFF']);

test('it stops waiting for a held table lock and keeps the tables already keyed', function () {
    if (DB::getDriverName() === 'sqlite') {
        $this->markTestSkipped('SQLite waits on busy_timeout for the whole database.');
    }

    pivotKeysPopulatedRelease();
    config(['database.connections.pivot_keys_reader' => config('database.connections.'.DB::getDefaultConnection())]);
    $reader = DB::connection('pivot_keys_reader');
    $reader->beginTransaction();
    $reader->table('taggables')->count();
    $migration = pivotKeysMigration();
    $migration->lockWaitSeconds = 1;

    try {
        expect(fn () => ReleaseSchema::requiringPrimaryKeys(fn () => $migration->up()))
            ->toThrow(QueryException::class);
    } finally {
        $reader->rollBack();
        DB::purge('pivot_keys_reader');
    }

    expect(pivotKeysState('user_group_user')['primary'])->toBe(PIVOT_KEYS['user_group_user'])
        ->and(pivotKeysState('user_group_role')['primary'])->toBe(PIVOT_KEYS['user_group_role'])
        ->and(pivotKeysState('taggables'))->toBe(['primary' => null, 'hasUnique' => true]);

    ReleaseSchema::requiringPrimaryKeys(fn () => pivotKeysMigration()->up());

    expectPivotsKeyed();
});
