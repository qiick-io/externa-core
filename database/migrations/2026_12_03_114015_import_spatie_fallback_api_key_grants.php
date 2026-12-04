<?php

declare(strict_types=1);

use App\Actions\ApiKeys\ImportSpatieFallbackGrantsAction;
use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Preserves the collection access of existing keys with a Spatie-only human owner. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! DB::connection()->pretending()) {
            app(ImportSpatieFallbackGrantsAction::class)->execute();
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the bounded API key grants on application rollback.');
    }
};
