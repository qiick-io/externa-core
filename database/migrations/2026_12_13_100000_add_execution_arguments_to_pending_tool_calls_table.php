<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Holds, encrypted, the full URL arguments a parked MCP call runs with once approved. The
 * `arguments` column keeps the cut copy (no query string or fragment) that people see and that
 * is logged; this column is never shown and is cleared when the call is decided or expires.
 * Additive and nullable, so a 1.5 process still writes and reads `pending_tool_calls`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pending_tool_calls', function (Blueprint $table): void {
            $table->text('execution_arguments')->nullable()->after('arguments');
        });
    }

    public function down(): void
    {
        Schema::table('pending_tool_calls', function (Blueprint $table): void {
            $table->dropColumn('execution_arguments');
        });
    }
};
