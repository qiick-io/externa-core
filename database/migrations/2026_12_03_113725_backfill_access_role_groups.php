<?php

declare(strict_types=1);

use App\Actions\Roles\BackfillAccessGroupsAction;
use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;

/** Preserves released super-admin access while applying exclusive live assignments. */
return new class extends Migration
{
    public function up(): void
    {
        app(BackfillAccessGroupsAction::class)->execute();
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException(
            'Keep the forward schema and use the access assignment restore command after removing super-admin.',
        );
    }
};
