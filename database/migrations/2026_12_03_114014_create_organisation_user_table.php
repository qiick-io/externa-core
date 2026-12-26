<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\ReleasedAccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Stores which organisation a user belongs to. Earlier 1.6 development builds kept it on the users table. */
return new class extends Migration
{
    private const string TABLE = 'organisation_user';

    /** Every step checks its result first, so an interrupted run on MySQL or MariaDB can continue. */
    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table): void {
                $table->id();
                $table->foreignUuid('organisation_id');
                $table->foreignId('user_id')->index();
                $table->timestamps();
                $table->unique(['organisation_id', 'user_id']);
                $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        } else {
            $this->completeInterruptedTable();
        }

        $hasDevelopmentColumn = Schema::hasColumn('users', 'organisation_id');
        $organisation = $hasDevelopmentColumn ? 'COALESCE(organisation_id, ?)' : '?';

        DB::table(self::TABLE)->insertUsing(
            ['organisation_id', 'user_id', 'created_at', 'updated_at'],
            DB::table('users')
                ->selectRaw($this->castToUuid($organisation), [ReleasedAccessDefaults::ORGANISATION_ID])
                ->addSelect(['id', 'created_at', 'updated_at'])
                ->whereNotIn('id', DB::table(self::TABLE)->select('user_id')),
        );

        if ($hasDevelopmentColumn) {
            $this->dropDevelopmentColumn();
        }
    }

    /** MySQL and MariaDB commit each statement: the table can exist without its keys. */
    private function completeInterruptedTable(): void
    {
        $foreignColumns = array_column(Schema::getForeignKeys(self::TABLE), 'columns');

        Schema::table(self::TABLE, function (Blueprint $table) use ($foreignColumns): void {
            if (! Schema::hasIndex(self::TABLE, ['user_id'])) {
                $table->index('user_id');
            }

            if (! Schema::hasIndex(self::TABLE, ['organisation_id', 'user_id'], 'unique')) {
                $table->unique(['organisation_id', 'user_id']);
            }

            if (! in_array(['organisation_id'], $foreignColumns, true)) {
                $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            }

            if (! in_array(['user_id'], $foreignColumns, true)) {
                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            }
        });
    }

    /** PostgreSQL does not convert a text parameter to uuid in a select list. */
    private function castToUuid(string $expression): string
    {
        return DB::getDriverName() === 'pgsql' ? str_replace('?', 'CAST(? AS uuid)', $expression) : $expression;
    }

    private function dropDevelopmentColumn(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $grammar = DB::connection()->getQueryGrammar();

            foreach (['users_assign_default_organisation', 'users_require_organisation'] as $trigger) {
                DB::statement('DROP TRIGGER IF EXISTS '.$grammar->wrap($trigger));
            }
        } elseif (in_array(['organisation_id'], array_column(Schema::getForeignKeys('users'), 'columns'), true)) {
            Schema::table('users', fn (Blueprint $table) => $table->dropForeign(['organisation_id']));
        }

        if (Schema::hasIndex('users', ['organisation_id'])) {
            Schema::table('users', fn (Blueprint $table) => $table->dropIndex(['organisation_id']));
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('organisation_id'));
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep organisation memberships on application rollback.');
    }
};
