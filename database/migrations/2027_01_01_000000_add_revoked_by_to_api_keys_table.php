<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Record future revokers without rewriting credentials or guessing historical actors. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_keys', fn (Blueprint $table) => $table->unsignedBigInteger('revoked_by')->nullable()->index());
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep credential revocation attribution when rolling back the application.');
    }
};
