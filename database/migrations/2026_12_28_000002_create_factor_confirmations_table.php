<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proofs that a person confirmed a change to their second factors. They live on the application
 * database, never in a cache, and one conditional update spends each of them once.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Shared with Externa 1.5.19 under this name: a database that ran it keeps the table and its rollback.
        if (Schema::hasTable('factor_confirmations')) {
            return;
        }

        Schema::create('factor_confirmations', function (Blueprint $table): void {
            // SHA-256 of the token the browser session holds.
            $table->string('id', 64)->primary();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->string('action', 191);
            $table->string('factors', 64);
            $table->string('binding', 64)->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factor_confirmations');
    }
};
