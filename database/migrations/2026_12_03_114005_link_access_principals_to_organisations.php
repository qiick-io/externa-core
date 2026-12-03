<?php

declare(strict_types=1);

use App\Actions\Roles\BackfillAccessPrincipalsAction;
use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Links Access principals to Externa's boundary and imports eligible released users. */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (! in_array(['organisation_id'], array_column(Schema::getForeignKeys('principals'), 'columns'), true)) {
            Schema::table('principals', function (Blueprint $table): void {
                $table->foreign('organisation_id')->references('id')->on('organisations')->restrictOnDelete();
            });
        }

        if (! DB::connection()->pretending()) {
            app(BackfillAccessPrincipalsAction::class)->execute();
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the principal references and identities on application rollback.');
    }
};
