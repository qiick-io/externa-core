<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Existing rows and older writers retain the MCP access recorded in their legacy scopes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_keys', function (Blueprint $table): void {
            $table->boolean('has_resource_mcp_access')->default(false);
        });
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the MCP access choice for credentials issued after this migration.');
    }
};
