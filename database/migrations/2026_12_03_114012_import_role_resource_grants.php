<?php

declare(strict_types=1);

use App\Actions\Roles\ImportRoleResourceGrantsAction;
use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Stages resource grants under the writer fence without changing the active reader. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! DB::connection()->pretending()) {
            app(ImportRoleResourceGrantsAction::class)->execute();
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the typed role grants on application rollback.');
    }
};
