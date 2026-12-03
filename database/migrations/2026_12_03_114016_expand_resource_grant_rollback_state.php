<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Keeps the rollout fence and durable narrowing evidence on the forward schema. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('access_rollout_state')) {
            Schema::create('access_rollout_state', function (Blueprint $table): void {
                $table->unsignedSmallInteger('id')->primary();
                $table->unsignedBigInteger('cutover_epoch')->default(0);
            });
        }

        DB::table('access_rollout_state')->insertOrIgnore(['id' => 1, 'cutover_epoch' => 0]);

        if (! Schema::hasTable('access_rollback_denials')) {
            Schema::create('access_rollback_denials', function (Blueprint $table): void {
                $table->uuid('grant_public_id')->primary();
                $table->uuid('organisation_id')->index();
                $table->string('source', 96);
                $table->uuid('source_public_id')->nullable();
                $table->uuid('scope_public_id')->nullable();
                $table->string('action_key', 96);
                $table->dateTime('recorded_at');
                $table->index(['source_public_id', 'organisation_id', 'scope_public_id', 'action_key'], 'access_rollback_credential_scope');
            });
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the resource grant rollback fence and its denial history.');
    }
};
