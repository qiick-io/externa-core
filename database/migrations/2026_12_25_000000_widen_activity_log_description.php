<?php

declare(strict_types=1);

use Database\Migrations\Support\LockWaitLimit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * laravel-audit writes descriptions of any length, and `audit:check` fails on MySQL and MariaDB while
 * the column is TEXT, which stops at 65,535 bytes. PostgreSQL and SQLite have no such limit.
 *
 * The package has the same migration, but Externa owns this table and does not load it.
 */
return new class extends Migration
{
    private const string TABLE = 'activity_log';

    public function up(): void
    {
        if (! Schema::getConnection() instanceof MySqlConnection) {
            return;
        }

        $description = array_column(Schema::getColumns(self::TABLE), null, 'name')['description'];

        // LONGTEXT must not shrink.
        if (in_array($description['type_name'], ['mediumtext', 'longtext'], true)) {
            return;
        }

        // MODIFY resets every attribute it does not repeat.
        LockWaitLimit::run(static fn () => Schema::table(self::TABLE, static function (Blueprint $table) use ($description): void {
            $table->addColumn('mediumText', 'description', [
                'nullable' => $description['nullable'],
                'collation' => $description['collation'],
                'comment' => $description['comment'],
            ])->change();
        }));
    }

    public function down(): void
    {
        // Narrowing would cut stored entries. An earlier release works with the wider column.
    }
};
