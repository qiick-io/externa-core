<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A new value ends every browser session of the account, whatever the session driver. */
return new class extends Migration
{
    public function up(): void
    {
        // Shared with Externa 1.5.19 under this name: a database that ran it keeps the column and its rollback.
        if (Schema::hasColumn('users', 'browser_session_version')) {
            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->uuid('browser_session_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('browser_session_version');
        });
    }
};
