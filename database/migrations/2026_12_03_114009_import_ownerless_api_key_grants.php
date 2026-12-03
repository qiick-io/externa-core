<?php

declare(strict_types=1);

use App\Actions\ApiKeys\ImportOwnerlessApiKeysAction;
use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Stages existing tokens with an immutable owner binding and their original resource ceilings. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! DB::connection()->pretending()) {
            app(ImportOwnerlessApiKeysAction::class)->execute();
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the API key bindings and grant history when rolling back the application.');
    }
};
