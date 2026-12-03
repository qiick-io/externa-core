<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Adds role-adoption fields while the installed schema and readers are still compatible. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('user_groups', 'is_instance')) {
            Schema::table('user_groups', function (Blueprint $table): void {
                $table->boolean('is_instance')->default(false);
            });
        }

        if (! Schema::hasColumn('user_groups', 'split_from_group_id')) {
            Schema::table('user_groups', function (Blueprint $table): void {
                // Provenance remains available even if the original group is deleted later.
                $table->unsignedBigInteger('split_from_group_id')->nullable()->unique();
            });
        }

        if (! Schema::hasColumn('user_group_user', 'expires_at')) {
            Schema::table('user_group_user', function (Blueprint $table): void {
                $table->dateTime('expires_at')->nullable()->index();
            });
        }

        if (! Schema::hasTable('archived_access_assignments')) {
            Schema::create('archived_access_assignments', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('source_key', 191);
                $table->json('original_assignment');
                $table->dateTime('archived_at');
                $table->dateTime('restored_at')->nullable();
                $table->unique(['user_id', 'source_key']);
            });
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException(
            'Keep the forward schema so archived assignments and group provenance survive an application rollback.',
        );
    }
};
