<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;

/**
 * The 1.6 migrations fill the access tables, but MySQL and MariaDB can keep planning with the
 * statistics of the empty tables. A permission query then runs for minutes instead of milliseconds.
 */
return new class extends Migration
{
    private const array IMPORTED_TABLES = ['users', 'roles', 'user_groups', 'api_keys', 'principals', 'resource_grants', 'resource_grant_terms'];

    public function up(): void
    {
        if (DB::connection() instanceof MySqlConnection) {
            DB::select('analyze table '.implode(', ', array_map(DB::getQueryGrammar()->wrapTable(...), self::IMPORTED_TABLES)));
        }
    }

    public function down(): void {}
};
