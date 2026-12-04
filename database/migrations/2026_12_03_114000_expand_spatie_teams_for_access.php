<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\ReleasedAccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/support/ReleasedAccessDefaults.php';

/** Adds nullable team UUIDs so old writers remain compatible through expansion. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organisations')) {
            Schema::create('organisations', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->datetimes();
            });
        }

        $createdAt = Date::now('UTC');

        if (! DB::table('organisations')->where('id', ReleasedAccessDefaults::ORGANISATION_ID)->exists()) {
            DB::table('organisations')->insert([
                'id' => ReleasedAccessDefaults::ORGANISATION_ID,
                'name' => 'Default',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        foreach (['roles', 'model_has_roles', 'model_has_permissions'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'organisation_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->uuid('organisation_id')->nullable();
                });
            }
        }

        if (! Schema::hasColumn('roles', 'public_id')) {
            Schema::table('roles', function (Blueprint $table): void {
                $table->uuid('public_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException(
            'Keep the forward team and organisation columns for compatible application rollback.',
        );
    }
};
