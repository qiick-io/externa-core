<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\ReleasedAccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__.'/support/ReleasedAccessDefaults.php';

/** Adds Access identity, boundary and membership fields around the released group keys. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $connection = Schema::getConnection();
        $exactCollation = $connection instanceof MySqlConnection
            ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
            : null;

        $groupColumns = [
            'public_id' => fn (Blueprint $table) => $table->uuid('public_id')->nullable(),
            'organisation_id' => fn (Blueprint $table) => $table->uuid('organisation_id')->nullable()->index(),
            'metadata' => fn (Blueprint $table) => $table->json('metadata')->nullable(),
            'source' => fn (Blueprint $table) => $table->string('source', 16)->nullable(),
            'source_connection_public_id' => fn (Blueprint $table) => $table->uuid('source_connection_public_id')->nullable(),
            'external_id' => fn (Blueprint $table) => $table->string('external_id')->nullable()->collation($exactCollation),
        ];
        $membershipColumns = [
            'starts_at' => fn (Blueprint $table) => $table->dateTime('starts_at')->nullable(),
            'source' => fn (Blueprint $table) => $table->string('source', 16)->nullable(),
            'granted_by' => fn (Blueprint $table) => $table->foreignId('granted_by')->nullable()->index()->constrained('users')->nullOnDelete(),
        ];

        foreach (['user_groups' => $groupColumns, 'user_group_user' => $membershipColumns] as $tableName => $columns) {
            foreach ($columns as $column => $addColumn) {
                if (! Schema::hasColumn($tableName, $column)) {
                    Schema::table($tableName, $addColumn);
                }
            }
        }

        foreach (['user_group_user' => 'user_id', 'user_group_role' => 'role_id'] as $tableName => $column) {
            if (! Schema::hasIndex($tableName, [$column])) {
                Schema::table($tableName, fn (Blueprint $table) => $table->index($column));
            }
        }

        if ($connection->pretending()) {
            return;
        }

        DB::table('user_groups')->whereNull('public_id')->lazyById(500)->each(function (object $group): void {
            DB::table('user_groups')->where('id', $group->id)->whereNull('public_id')->update(['public_id' => (string) Str::uuid7()]);
        });
        DB::table('user_groups')->where('is_instance', false)->whereNull('organisation_id')
            ->update(['organisation_id' => ReleasedAccessDefaults::ORGANISATION_ID]);
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the assigned group UUIDs, boundaries and membership provenance on application rollback.');
    }
};
