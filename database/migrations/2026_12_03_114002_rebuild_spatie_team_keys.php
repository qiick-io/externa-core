<?php

declare(strict_types=1);

use App\Actions\Roles\BackfillSpatieTeamsAction;
use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/** Enforces the expanded team keys and preserves legacy references during a fenced rebuild. */
return new class extends Migration
{
    private const array PIVOT_REFERENCES = [
        'model_has_roles' => ['role_id', 'roles'],
        'model_has_permissions' => ['permission_id', 'permissions'],
    ];

    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->pretending()) {
            return;
        }

        app(BackfillSpatieTeamsAction::class)->execute();
        $this->assertValidTeamKeys();

        match (DB::getDriverName()) {
            'sqlite' => $this->rebuildSqlite(),
            'pgsql' => DB::transaction(fn () => $this->rebuildServer()),
            'mysql', 'mariadb' => $this->rebuildServer(),
            default => throw new RuntimeException('This database driver does not support the Externa team-key rebuild.'),
        };

        config(['permission.teams' => true]);
        $registrar = app(PermissionRegistrar::class);
        $registrar->initializeCache();
        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the rebuilt team keys and roll back using a teams-aware application build.');
    }

    private function assertValidTeamKeys(): void
    {
        foreach (self::PIVOT_REFERENCES as $tableName => [$subjectColumn, $parentTable]) {
            $unresolved = DB::table($tableName)
                ->leftJoin($parentTable, $parentTable.'.id', '=', $tableName.'.'.$subjectColumn)
                ->leftJoin('organisations', 'organisations.id', '=', $tableName.'.organisation_id')
                ->whereNull($parentTable.'.id')->orWhereNull('organisations.id');

            if ($unresolved->exists()) {
                throw new RuntimeException("Resolve unmapped teams or orphaned rows in {$tableName} before rebuilding its keys.");
            }

            $duplicates = DB::table($tableName)->select('organisation_id', $subjectColumn, 'model_id', 'model_type')
                ->groupBy('organisation_id', $subjectColumn, 'model_id', 'model_type')->havingRaw('COUNT(*) > 1');

            if ($duplicates->exists()) {
                throw new RuntimeException("Resolve duplicate target assignments in {$tableName} before rebuilding its keys.");
            }
        }
    }

    private function rebuildServer(): void
    {
        foreach (self::PIVOT_REFERENCES as $tableName => [$subjectColumn]) {
            $teamKey = ['organisation_id', $subjectColumn, 'model_id', 'model_type'];

            if (Schema::hasIndex($tableName, $teamKey, 'primary')) {
                continue;
            }

            // MySQL persists completed ALTERs immediately. Catalog checks resume from that phase.
            if (! Schema::hasIndex($tableName, $tableName.'_subject_index')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName, $subjectColumn): void {
                    $table->index($subjectColumn, $tableName.'_subject_index');
                });
            }

            if (DB::getDriverName() === 'pgsql') {
                Schema::table($tableName, function (Blueprint $table) use ($tableName, $teamKey): void {
                    $table->uuid('organisation_id')->change();
                    $table->dropPrimary($tableName.'_'.$teamKey[1].'_model_type_primary');
                    $table->primary($teamKey, $tableName.'_team_primary');
                });
            } else {
                $types = array_column(Schema::getColumns($tableName), 'type', 'name');
                $teamType = strtolower((string) ($types['organisation_id'] ?? ''));

                if (! in_array($teamType, ['char(36)', 'uuid'], true)) {
                    throw new RuntimeException("Unexpected {$tableName}.organisation_id column type: {$teamType}.");
                }

                DB::statement("ALTER TABLE {$tableName} MODIFY organisation_id {$teamType} NOT NULL, DROP PRIMARY KEY,"
                    ." ADD PRIMARY KEY (organisation_id, {$subjectColumn}, model_id, model_type)");
            }
        }

        $roleColumns = array_column(Schema::getColumns('roles'), 'nullable', 'name');

        if ($roleColumns['public_id']) {
            Schema::table('roles', fn (Blueprint $table) => $table->uuid('public_id')->change());
        }

        if (! Schema::hasColumn('roles', 'organisation_key')) {
            $expression = DB::getDriverName() === 'pgsql'
                ? "COALESCE(organisation_id::text, '')"
                : "COALESCE(CAST(organisation_id AS CHAR(36)), '')";
            Schema::table('roles', fn (Blueprint $table) => $table->string('organisation_key', 36)->storedAs($expression));
        }

        foreach ([
            'roles_public_id_unique' => ['public_id'],
            'roles_organisation_name_guard_unique' => ['organisation_key', 'name', 'guard_name'],
        ] as $indexName => $columns) {
            if (! Schema::hasIndex('roles', $indexName)) {
                Schema::table('roles', fn (Blueprint $table) => $table->unique($columns, $indexName));
            }
        }

        if (Schema::hasIndex('roles', 'roles_name_guard_name_unique')) {
            Schema::table('roles', fn (Blueprint $table) => $table->dropUnique('roles_name_guard_name_unique'));
        }
    }

    private function rebuildSqlite(): void
    {
        $alreadyRebuilt = Schema::hasColumn('roles', 'organisation_key');

        if (! $alreadyRebuilt) {
            // SQLite ignores PRAGMA foreign_keys inside a transaction. The migration opens its own.
            if (DB::transactionLevel() !== 0) {
                throw new RuntimeException('Run the SQLite team-key rebuild outside an existing transaction.');
            }

            Schema::withoutForeignKeyConstraints(function (): void {
                DB::transaction(function (): void {
                    $sequence = DB::table('sqlite_sequence')->where('name', 'roles')->value('seq');
                    $this->rebuildSqliteRoles();

                    if ($sequence !== null) {
                        $currentSequence = DB::table('sqlite_sequence')->where('name', 'roles')->value('seq');

                        if ($currentSequence === null || (int) $currentSequence < (int) $sequence) {
                            DB::table('sqlite_sequence')->updateOrInsert(['name' => 'roles'], ['seq' => $sequence]);
                        }
                    }

                    foreach (self::PIVOT_REFERENCES as $tableName => [$subjectColumn, $parentTable]) {
                        $this->rebuildSqlitePivot($tableName, $subjectColumn, $parentTable);
                    }

                    $this->assertSqliteReferences();
                });
            });
        }

        $this->assertSqliteReferences();

        if ((int) DB::scalar('PRAGMA foreign_keys') !== 1) {
            throw new RuntimeException('SQLite foreign keys must be enabled after rebuilding the Spatie team keys.');
        }
    }

    private function rebuildSqliteRoles(): void
    {
        $columns = ['id', 'name', 'guard_name', 'is_system', 'is_assignable', 'created_at', 'updated_at', 'organisation_id', 'public_id'];
        Schema::create('access_rebuild_roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->boolean('is_system')->default(false);
            $table->boolean('is_assignable')->default(true);
            $table->timestamps();
            $table->uuid('organisation_id')->nullable();
            $table->uuid('public_id');
            $table->string('organisation_key', 36)->storedAs("COALESCE(organisation_id, '')");
        });

        $this->swapSqliteTable('roles', $columns, 'roles_name_guard_name_unique');
        Schema::table('roles', function (Blueprint $table): void {
            $table->unique('public_id');
            $table->unique(['organisation_key', 'name', 'guard_name'], 'roles_organisation_name_guard_unique');
        });
    }

    private function rebuildSqlitePivot(string $tableName, string $subjectColumn, string $parentTable): void
    {
        $columns = ['organisation_id', $subjectColumn, 'model_id', 'model_type'];
        Schema::create('access_rebuild_'.$tableName, function (Blueprint $table) use ($columns, $subjectColumn, $parentTable): void {
            $table->uuid('organisation_id');
            $table->unsignedBigInteger($subjectColumn);
            $table->unsignedBigInteger('model_id');
            $table->string('model_type');
            $table->primary($columns);
            $table->foreign($subjectColumn)->references('id')->on($parentTable)->cascadeOnDelete();
        });

        $this->swapSqliteTable($tableName, $columns);
        Schema::table($tableName, fn (Blueprint $table) => $table->index($subjectColumn, $tableName.'_subject_index'));
    }

    /** @param list<string> $columns */
    private function swapSqliteTable(string $tableName, array $columns, ?string $droppedIndex = null): void
    {
        $indexesAndTriggers = DB::table('sqlite_master')->where('tbl_name', $tableName)
            ->whereIn('type', ['index', 'trigger'])->whereNotNull('sql')->orderBy('type')->get(['name', 'sql']);
        $shadowName = 'access_rebuild_'.$tableName;

        if (array_diff(Schema::getColumnListing($tableName), $columns) !== []) {
            throw new RuntimeException("The {$tableName} table has unexpected columns. Review the rebuild before proceeding.");
        }

        $before = DB::table($tableName);
        $after = DB::table($shadowName);
        $after->insertUsing($columns, (clone $before)->select($columns));

        if ($before->count() !== $after->count()
            || $this->hasSqliteRowDifferences($tableName, $shadowName, $columns)
            || $this->hasSqliteRowDifferences($shadowName, $tableName, $columns)) {
            throw new RuntimeException("Copied rows differ from the original {$tableName} rows.");
        }

        Schema::drop($tableName);
        Schema::rename($shadowName, $tableName);

        foreach ($indexesAndTriggers as $definition) {
            if ($definition->name !== $droppedIndex) {
                DB::unprepared((string) $definition->sql);
            }
        }
    }

    /** @param list<string> $columns */
    private function hasSqliteRowDifferences(string $tableName, string $comparedTable, array $columns): bool
    {
        return DB::table($tableName, 'source_rows')->whereNotExists(function (Builder $comparison) use ($comparedTable, $columns): void {
            $comparison->from($comparedTable, 'copied_rows');

            foreach ($columns as $column) {
                $comparison->whereRaw('"copied_rows"."'.$column.'" IS "source_rows"."'.$column.'"');
            }
        })->exists();
    }

    private function assertSqliteReferences(): void
    {
        if (DB::select('PRAGMA foreign_key_check') !== []) {
            throw new RuntimeException('The SQLite team-key rebuild found unresolved foreign keys.');
        }
    }
};
