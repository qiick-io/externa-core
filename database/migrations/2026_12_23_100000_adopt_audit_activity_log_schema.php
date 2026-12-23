<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\LockWaitLimit;
use Database\Migrations\Support\ReleasedAccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Database\Schema\IndexDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the laravel-audit columns and indexes to the existing activity log. No row is removed and no
 * existing column changes. Each step checks what is already there and commits on its own.
 *
 * On PostgreSQL one step blocks the table: a generated column rewrites it, and laravel-audit needs an
 * indexed one, which PostgreSQL has only as a stored column. It runs before the backfill and the
 * indexes, when the rewrite is smallest. The indexes are built concurrently.
 *
 * `subject_ref` and `causer_ref` hold every kind of key as text; the integer columns of 1.5 stay.
 * An earlier release inserts entries without the new columns, during the upgrade or after a
 * rollback, and a 1.6 process without those it did not find yet: the database fills in what the chain, the erasure and the resources need.
 */
return new class extends Migration
{
    private const string TABLE = 'activity_log';

    /** Each step commits on its own, so no lock lasts longer than one step. A stopped run continues where it was. */
    public $withinTransaction = false;

    private const int BACKFILL_CHUNK = 5000;

    public function up(): void
    {
        LockWaitLimit::run($this->adopt(...));
    }

    private function adopt(): void
    {
        $this->addColumns();
        $this->fillColumnsOnInsert();
        $this->backfill();
        // Only now: audit:seal needs this column, and must not seal an entry before it has its chain.
        $this->addColumn('chain_position', static fn (Blueprint $table) => $table->unsignedBigInteger('chain_position')->nullable());
        $this->addIndexes();
    }

    private function addColumns(): void
    {
        $connection = Schema::getConnection();
        // Case-exact and without padding, so two identifiers never match by accident.
        $binaryCollation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;
        $binary = static fn (ColumnDefinition $column): ColumnDefinition => $binaryCollation === null
            ? $column->nullable()
            : $column->nullable()->collation($binaryCollation);

        $columns = [
            'public_id' => static fn (Blueprint $table) => $binary($table->uuid('public_id')),
            'subject_ref' => static fn (Blueprint $table) => $binary($table->string('subject_ref', 64)),
            'causer_ref' => static fn (Blueprint $table) => $binary($table->string('causer_ref', 64)),
            'request_id' => static fn (Blueprint $table) => $binary($table->string('request_id', 128)),
            'trace_id' => static fn (Blueprint $table) => $binary($table->char('trace_id', 32)),
            'actor_principal_public_id' => static fn (Blueprint $table) => $binary($table->uuid('actor_principal_public_id')),
            'owner_principal_public_id' => static fn (Blueprint $table) => $binary($table->uuid('owner_principal_public_id')),
            'subject_morph_uuid' => static fn (Blueprint $table) => $binary($table->uuid('subject_morph_uuid')),
            'causer_morph_uuid' => static fn (Blueprint $table) => $binary($table->uuid('causer_morph_uuid')),
            'api_key_id' => static fn (Blueprint $table) => $binary($table->uuid('api_key_id')),
            'api_key_created_by' => static fn (Blueprint $table) => $binary($table->uuid('api_key_created_by')),
            'is_erasure_record' => static fn (Blueprint $table) => $table->boolean('is_erasure_record')->default(false),
            'content_hash' => static fn (Blueprint $table) => $binary($table->string('content_hash')),
            'previous_hash' => static fn (Blueprint $table) => $binary($table->string('previous_hash')),
            'chain_key' => static fn (Blueprint $table) => $binary($table->string('chain_key', 64)),
            'personal_digest' => static fn (Blueprint $table) => $binary($table->string('personal_digest')),
            'personal_salt' => static fn (Blueprint $table) => $binary($table->string('personal_salt', 64)),
            'batch_uuid' => static fn (Blueprint $table) => $binary($table->uuid('batch_uuid')),
            'retain_until' => static fn (Blueprint $table) => $table->dateTime('retain_until')->nullable(),
            'anonymised_at' => static fn (Blueprint $table) => $table->dateTime('anonymised_at')->nullable(),
            'previous_created_at' => static fn (Blueprint $table) => $table->dateTime('previous_created_at')->nullable(),
            // A stored column copies the whole table on MySQL and is refused by SQLite. PostgreSQL
            // cannot index a virtual one, not even in 18.
            'chain_partition' => static fn (Blueprint $table) => $connection->getDriverName() === 'pgsql'
                ? $table->string('chain_partition', 64)->nullable()->storedAs("coalesce(chain_key, '')")
                : $binary($table->string('chain_partition', 64))->virtualAs("coalesce(chain_key, '')"),
            // 0 is the row format of Externa 1.x, whose owners are looked up in its properties. Last, because a 1.6
            // process writes only the columns it finds: an entry with the version of the package has all of them.
            'schema_version' => static fn (Blueprint $table) => $table->unsignedSmallInteger('schema_version')->default(0),
        ];

        foreach ($columns as $name => $addColumn) {
            $this->addColumn($name, $addColumn);
        }
    }

    /** @param Closure(Blueprint): ColumnDefinition $define */
    private function addColumn(string $name, Closure $define): void
    {
        if (! Schema::hasColumn(self::TABLE, $name)) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $define($table)->instant());
        }
    }

    private function fillColumnsOnInsert(): void
    {
        $connection = Schema::getConnection();

        if ($connection instanceof MySqlConnection) {
            foreach ($this->missingValues() as $column => $expression) {
                DB::statement('alter table '.self::TABLE." alter column {$column} set default ({$expression})");
            }

            return;
        }

        // Only MySQL and MariaDB accept another column in a default.
        if ($connection->getDriverName() === 'pgsql') {
            $assignments = '';

            foreach ($this->missingValues('new.') as $column => $expression) {
                $assignments .= "new.{$column} := coalesce(new.{$column}, {$expression}); ";
            }

            DB::unprepared(<<<SQL
                create or replace function activity_log_fill_audit_columns() returns trigger language plpgsql as $$
                begin
                    {$assignments}
                    return new;
                end $$;
                create or replace trigger activity_log_fill_audit_columns before insert on activity_log
                    for each row execute function activity_log_fill_audit_columns();
                SQL);

            return;
        }

        $assignments = [];

        foreach ($this->missingValues('new.') as $column => $expression) {
            $assignments[] = "{$column} = coalesce({$column}, {$expression})";
        }

        DB::unprepared('create trigger if not exists activity_log_fill_audit_columns after insert on activity_log when '.$this->isIncomplete('new.').'
            begin update activity_log set '.implode(', ', $assignments).' where id = new.id; end');
    }

    /**
     * Entries written before the database filled the columns: by 1.5, or by a 1.6 process that found only
     * some of them. One statement per range of ids, so no lock covers the whole table.
     */
    private function backfill(): void
    {
        $lastId = (int) DB::table(self::TABLE)->max('id');
        $values = [];

        foreach ($this->missingValues() as $column => $expression) {
            $values[$column] = DB::raw("coalesce({$column}, {$expression})");
        }

        for ($fromId = (int) DB::table(self::TABLE)->min('id'); $fromId <= $lastId; $fromId += self::BACKFILL_CHUNK) {
            DB::table(self::TABLE)->whereBetween('id', [$fromId, $fromId + self::BACKFILL_CHUNK - 1])->whereRaw($this->isIncomplete())->update($values);
        }
    }

    private function isIncomplete(string $row = ''): string
    {
        return "({$row}public_id is null or {$row}chain_key is null or ({$row}subject_id is not null and {$row}subject_ref is null)"
            ." or ({$row}causer_id is not null and {$row}causer_ref is null))";
    }

    /** @return array<string, string> SQL for the values an earlier release leaves out, by column */
    private function missingValues(string $row = ''): array
    {
        $driver = DB::getDriverName();
        $text = match ($driver) {
            'mysql', 'mariadb' => 'char',
            'pgsql' => 'varchar',
            default => 'text',
        };
        $uuid = match ($driver) {
            'mysql', 'mariadb' => 'uuid()',
            'pgsql' => 'gen_random_uuid()',
            default => "lower(hex(randomblob(4)) || '-' || hex(randomblob(2)) || '-4' || substr(hex(randomblob(2)), 2) || '-8' || substr(hex(randomblob(2)), 2) || '-' || hex(randomblob(6)))",
        };
        // SQLite assigns the default organisation in a trigger of its own, before or after this one.
        $organisation = $driver === 'sqlite'
            ? "coalesce({$row}organisation_id, '".ReleasedAccessDefaults::ORGANISATION_ID."')"
            : "cast({$row}organisation_id as {$text})";

        return [
            'subject_ref' => "cast({$row}subject_id as {$text})",
            'causer_ref' => "cast({$row}causer_id as {$text})",
            'chain_key' => "lower({$organisation})",
            'public_id' => $uuid,
        ];
    }

    private function addIndexes(): void
    {
        $indexes = [
            'activity_log_subject_ref' => ['subject_type', 'subject_ref'],
            'activity_log_causer_ref' => ['causer_type', 'causer_ref'],
            'activity_log_organisation_created_at' => ['organisation_id', 'created_at'],
            'activity_log_log_name_created_at' => ['log_name', 'created_at'],
            'activity_log_chain_key_id' => ['chain_key', 'id'],
            'activity_log_schema_version_id' => ['schema_version', 'id'],
        ];

        foreach (['event', 'request_id', 'trace_id', 'actor_principal_public_id', 'owner_principal_public_id', 'subject_morph_uuid', 'causer_morph_uuid',
            'api_key_id', 'api_key_created_by', 'is_erasure_record', 'content_hash', 'previous_hash', 'batch_uuid', 'retain_until', 'anonymised_at', 'created_at'] as $name) {
            $indexes["activity_log_{$name}_index"] = [$name];
        }

        foreach ($indexes as $name => $columns) {
            $this->addIndex($name, static fn (Blueprint $table) => $table->index($columns, $name));
        }

        foreach (['activity_log_public_id_unique' => ['public_id'], 'activity_log_chain_position_unique' => ['chain_partition', 'chain_position']] as $name => $columns) {
            $this->addIndex($name, static fn (Blueprint $table) => $table->unique($columns, $name));
        }
    }

    /** @param Closure(Blueprint): IndexDefinition $define */
    private function addIndex(string $name, Closure $define): void
    {
        $isPostgres = DB::getDriverName() === 'pgsql';

        // A concurrent build that was stopped leaves an invalid index with the name.
        if ($isPostgres && DB::scalar('select not indisvalid from pg_index where indexrelid = to_regclass(?)', [$name], useReadPdo: false) === true) {
            DB::statement("drop index concurrently {$name}");
        }

        if (! Schema::hasIndex(self::TABLE, $name)) {
            Schema::table(self::TABLE, static fn (Blueprint $table) => $isPostgres ? $define($table)->online() : $define($table)->inplace()->lock('none'));
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the activity log columns on application rollback: an earlier release ignores them, and dropping them would lose legal holds and the hash chain.');
    }
};
