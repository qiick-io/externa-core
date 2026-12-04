<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\ReleasedAccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/support/ReleasedAccessDefaults.php';

/** Assigns the released installation's users and history to its stable default organisation. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', config()->string('activitylog.table_name', 'activity_log')] as $name) {
            if (DB::getDriverName() === 'sqlite') {
                $this->expandSqlite($name);

                continue;
            }

            if (! Schema::hasColumn($name, 'organisation_id')) {
                Schema::table($name, fn (Blueprint $table) => $table->uuid('organisation_id')->default(ReleasedAccessDefaults::ORGANISATION_ID));
            }

            if (! Schema::hasIndex($name, ['organisation_id'])) {
                Schema::table($name, fn (Blueprint $table) => $table->index('organisation_id'));
            }

            if (! in_array(['organisation_id'], array_column(Schema::getForeignKeys($name), 'columns'), true)) {
                Schema::table($name, fn (Blueprint $table) => $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete());
            }
        }
    }

    /** SQLite's inline REFERENCES preserves the released expression indexes and incoming foreign keys. */
    private function expandSqlite(string $name): void
    {
        $grammar = DB::connection()->getQueryGrammar();
        $table = $grammar->wrapTable($name);
        $defaultTrigger = $grammar->wrap($name.'_assign_default_organisation');
        $updateTrigger = $grammar->wrap($name.'_require_organisation');
        $defaultOrganisation = ReleasedAccessDefaults::ORGANISATION_ID;

        if (! Schema::hasColumn($name, 'organisation_id')) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN organisation_id varchar REFERENCES organisations(id) ON DELETE RESTRICT");
        }

        DB::table($name)->whereNull('organisation_id')->update(['organisation_id' => $defaultOrganisation]);

        if (! Schema::hasIndex($name, ['organisation_id'])) {
            Schema::table($name, fn (Blueprint $table) => $table->index('organisation_id'));
        }

        DB::statement(<<<SQL
            CREATE TRIGGER IF NOT EXISTS {$defaultTrigger}
            AFTER INSERT ON {$table} WHEN NEW.organisation_id IS NULL
            BEGIN
                UPDATE {$table} SET organisation_id = '{$defaultOrganisation}' WHERE id = NEW.id;
            END
            SQL);
        DB::statement(<<<SQL
            CREATE TRIGGER IF NOT EXISTS {$updateTrigger}
            BEFORE UPDATE OF organisation_id ON {$table} WHEN NEW.organisation_id IS NULL
            BEGIN
                SELECT RAISE(ABORT, 'Organisation is required');
            END
            SQL);
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep user and activity organisation boundaries on application rollback.');
    }
};
