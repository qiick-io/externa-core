<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Separates product activation from the epoch understood by the rollback binary. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_rollout_state', function (Blueprint $table): void {
            $table->string('activation_staged_digest', 64)->nullable();
            $table->boolean('is_live')->default(false);
        });
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('The compatibility binary keeps the activation checkpoint on the forward schema.');
    }
};
