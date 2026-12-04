<?php

declare(strict_types=1);

use App\Actions\ApiKeys\ImportOwnedApiKeysAction;
use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Preserves released human-owned tokens and records the existing unverified-owner compatibility exception. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! Schema::hasColumn('api_keys', 'has_legacy_unverified_owner')) {
            Schema::table('api_keys', fn (Blueprint $table) => $table->boolean('has_legacy_unverified_owner')->default(false));
        }

        if (! DB::connection()->pretending()) {
            app(ImportOwnedApiKeysAction::class)->execute();
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the original human credential bindings on application rollback.');
    }
};
