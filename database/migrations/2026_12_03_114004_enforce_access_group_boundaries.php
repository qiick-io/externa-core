<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\SqliteAccessTableRebuildService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Enforces the Access group schema while retaining the legacy global name index. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->pretending()) {
            return;
        }

        match (DB::getDriverName()) {
            'sqlite' => $this->rebuildSqlite(),
            'pgsql' => DB::transaction($this->enforceServer(...)),
            'mysql', 'mariadb' => $this->enforceMysql(),
            default => throw new RuntimeException('This database driver does not support the Externa group rebuild.'),
        };
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep Access group boundaries and membership data on application rollback.');
    }

    private function rebuildSqlite(): void
    {
        require_once __DIR__.'/support/SqliteAccessTableRebuildService.php';

        if (DB::transactionLevel() !== 0) {
            throw new RuntimeException('Run the SQLite group rebuild outside an existing transaction.');
        }

        Schema::withoutForeignKeyConstraints(function (): void {
            DB::transaction(function (): void {
                if (! Schema::hasColumn('user_groups', 'organisation_key')) {
                    Schema::create('access_rebuild_user_groups', function (Blueprint $table): void {
                        $table->id();
                        $table->uuid('public_id');
                        $table->string('name');
                        $table->text('description')->nullable();
                        $table->json('metadata')->nullable();
                        $table->foreignUuid('organisation_id')->nullable()->constrained('organisations')->restrictOnDelete();
                        $table->boolean('is_instance')->default(false);
                        $table->unsignedBigInteger('split_from_group_id')->nullable();
                        $table->string('source', 16)->nullable();
                        $table->uuid('source_connection_public_id')->nullable();
                        $table->string('external_id')->nullable();
                        $table->datetimes();
                        $table->softDeletesDatetime();

                        foreach ($this->generatedKeys() as $key => $expression) {
                            $table->string($key, 36)->storedAs($expression);
                        }
                    });

                    (new SqliteAccessTableRebuildService)->replace('user_groups', [
                        'id', 'public_id', 'name', 'description', 'metadata', 'organisation_id', 'is_instance', 'split_from_group_id',
                        'source', 'source_connection_public_id', 'external_id', 'created_at', 'updated_at', 'deleted_at',
                    ]);
                }

                $this->ensureIndexes();

                foreach (['INSERT', 'UPDATE'] as $event) {
                    $suffix = strtolower($event);
                    DB::statement("CREATE TRIGGER IF NOT EXISTS user_groups_instance_org_xor_{$suffix}"
                        ." BEFORE {$event} ON user_groups FOR EACH ROW"
                        .' WHEN NEW.is_instance AND NEW.organisation_id IS NOT NULL'
                        ." BEGIN SELECT RAISE(ABORT, 'is_instance requires null organisation_id'); END");
                }

                $this->assertSqliteReferences();
            });
        });

        $this->assertSqliteReferences();

        if ((int) DB::scalar('PRAGMA foreign_keys') !== 1) {
            throw new RuntimeException('SQLite foreign keys must be enabled after rebuilding the group boundaries.');
        }
    }

    private function assertSqliteReferences(): void
    {
        if (DB::select('PRAGMA foreign_key_check') !== []) {
            throw new RuntimeException('The SQLite group rebuild found unresolved foreign keys.');
        }
    }

    private function enforceMysql(): void
    {
        // TIMESTAMP is read through the session zone during conversion to DATETIME.
        $originalTimezone = DB::scalar('SELECT @@session.time_zone');
        DB::statement("SET time_zone = '+00:00'");

        try {
            foreach (['user_groups', 'user_group_user', 'user_group_role'] as $tableName) {
                foreach (Schema::getColumns($tableName) as $column) {
                    if (in_array($column['name'], ['created_at', 'updated_at', 'deleted_at'], true) && $column['type_name'] === 'timestamp') {
                        Schema::table($tableName, fn (Blueprint $table) => $table->dateTime($column['name'])->nullable()->change());
                    }
                }
            }

            $this->enforceServer();
        } finally {
            DB::statement('SET time_zone = ?', [$originalTimezone]);
        }
    }

    private function enforceServer(): void
    {
        $columns = array_column(Schema::getColumns('user_groups'), 'nullable', 'name');

        if ($columns['public_id']) {
            Schema::table('user_groups', fn (Blueprint $table) => $table->uuid('public_id')->change());
        }

        foreach ($this->generatedKeys() as $key => $expression) {
            if (! Schema::hasColumn('user_groups', $key)) {
                Schema::table('user_groups', fn (Blueprint $table) => $table->string($key, 36)->storedAs($expression));
            }
        }

        if (! in_array(['organisation_id'], array_column(Schema::getForeignKeys('user_groups'), 'columns'), true)) {
            Schema::table('user_groups', fn (Blueprint $table) => $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete());
        }

        $this->ensureIndexes();

        $constraints = DB::table('information_schema.table_constraints')
            ->where('table_name', 'user_groups')->where('constraint_name', 'user_groups_instance_org_xor');

        if (DB::getDriverName() === 'pgsql') {
            $constraints->whereRaw('table_schema = current_schema()');
        } else {
            $constraints->where('table_schema', DB::connection()->getDatabaseName());
        }

        if (! $constraints->exists()) {
            DB::statement('ALTER TABLE user_groups ADD CONSTRAINT user_groups_instance_org_xor CHECK (NOT is_instance OR organisation_id IS NULL)');
        }
    }

    /** @return array<string, string> */
    private function generatedKeys(): array
    {
        $cast = static fn (string $column): string => match (DB::getDriverName()) {
            'mysql', 'mariadb' => "CAST({$column} AS CHAR(36))",
            'pgsql' => "{$column}::text",
            default => $column,
        };

        return [
            'organisation_key' => "COALESCE({$cast('organisation_id')}, '')",
            'source_connection_key' => "COALESCE({$cast('source_connection_public_id')}, '')",
            'deletion_key' => "CASE WHEN deleted_at IS NULL THEN '' ELSE {$cast('public_id')} END",
        ];
    }

    private function ensureIndexes(): void
    {
        foreach ([
            'user_groups_public_id_unique' => ['public_id'],
            'user_groups_organisation_name_unique' => ['organisation_key', 'name', 'deletion_key'],
            'user_groups_organisation_source_external_unique' => ['organisation_key', 'source', 'source_connection_key', 'external_id', 'deletion_key'],
        ] as $name => $columns) {
            if (! Schema::hasIndex('user_groups', $name)) {
                Schema::table('user_groups', fn (Blueprint $table) => $table->unique($columns, $name));
            }
        }
    }
};
