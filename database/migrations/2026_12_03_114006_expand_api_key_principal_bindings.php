<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\ReleasedAccessDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/support/ReleasedAccessDefaults.php';

/** Adds Access ownership and ceiling identities without changing credential material. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        foreach (['organisation_id' => 'organisations', 'owner_principal_id' => 'principals', 'ceiling_principal_id' => 'principals'] as $column => $parent) {
            if (! Schema::hasColumn('api_keys', $column)) {
                Schema::table('api_keys', fn (Blueprint $table) => $table->uuid($column)->nullable());
            }

            if (! Schema::hasIndex('api_keys', [$column])) {
                Schema::table('api_keys', fn (Blueprint $table) => $table->index($column));
            }

            if (! in_array([$column], array_column(Schema::getForeignKeys('api_keys'), 'columns'), true)) {
                Schema::table('api_keys', fn (Blueprint $table) => $table->foreign($column)->references('id')->on($parent)->restrictOnDelete());
            }
        }

        if (! Schema::hasColumn('api_keys', 'ceiling_version')) {
            Schema::table('api_keys', fn (Blueprint $table) => $table->unsignedBigInteger('ceiling_version')->default(1));
        }

        DB::table('api_keys')->whereNull('organisation_id')->update(['organisation_id' => ReleasedAccessDefaults::ORGANISATION_ID]);
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep Access ownership and ceiling bindings when rolling back the application.');
    }
};
