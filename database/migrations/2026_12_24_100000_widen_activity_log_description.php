<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\LockWaitLimit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MySQL and MariaDB TEXT stops at 65,535 bytes, less than laravel-audit writes. Copies the table once
 * and blocks its writers meanwhile. The other databases have no such limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::getConnection() instanceof MySqlConnection) {
            return;
        }

        $description = array_column(Schema::getColumns('activity_log'), null, 'name')['description'];

        if (in_array($description['type_name'], ['mediumtext', 'longtext'], true)) {
            return;
        }

        // A change resets every attribute it does not repeat.
        LockWaitLimit::run(static fn () => Schema::table('activity_log', static fn (Blueprint $table) => $table->mediumText('description')
            ->nullable($description['nullable'])
            ->collation($description['collation'])
            ->comment((string) $description['comment'])
            ->change()));
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the wider description column on application rollback: an earlier release works with it, and narrowing it would cut entries off.');
    }
};
