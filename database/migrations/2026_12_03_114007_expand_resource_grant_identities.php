<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\ReleasedAccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__.'/support/ReleasedAccessDefaults.php';

/** Allocates stable source identities and tenant boundaries before resource-grant import. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        foreach (['collections', 'collection_permissions', 'file_permissions'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'public_id')) {
                Schema::table($tableName, fn (Blueprint $table) => $table->uuid('public_id')->nullable());
            }

            if (! Schema::hasIndex($tableName, ['public_id'], 'unique')) {
                Schema::table($tableName, fn (Blueprint $table) => $table->unique('public_id'));
            }

            DB::table($tableName)->whereNull('public_id')->lazyById(500)->each(function (object $row) use ($tableName): void {
                DB::table($tableName)->where('id', $row->id)->whereNull('public_id')->update(['public_id' => (string) Str::uuid7()]);
            });
        }

        foreach (['collections', 'files'] as $tableName) {
            if (! Schema::hasColumn($tableName, 'organisation_id')) {
                Schema::table($tableName, fn (Blueprint $table) => $table->uuid('organisation_id')->nullable());
            }

            DB::table($tableName)->whereNull('organisation_id')->update(['organisation_id' => ReleasedAccessDefaults::ORGANISATION_ID]);

            if (! Schema::hasIndex($tableName, ['organisation_id'])) {
                Schema::table($tableName, fn (Blueprint $table) => $table->index('organisation_id'));
            }

            if (! in_array(['organisation_id'], array_column(Schema::getForeignKeys($tableName), 'columns'), true)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete());
            }
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the resource boundaries and grant source identities on application rollback.');
    }
};
