<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Database\Migrations\Support\BackfillSpatieTeamsAction;
use Illuminate\Database\Migrations\Migration;

require_once __DIR__.'/support/BackfillSpatieTeamsAction.php';

/** Records legacy assignments in the installation's default team without changing the existing keys. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        app(BackfillSpatieTeamsAction::class)->execute();
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the assigned role and organisation UUIDs on application rollback.');
    }
};
