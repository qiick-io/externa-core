<?php

declare(strict_types=1);

namespace App\Services\Activity;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Lets the application write activity while the 1.6 migrations still have columns to add. */
final class ActivitySchemaService
{
    private const string ADOPTION_MIGRATION = '2026_12_23_100000_adopt_audit_activity_log_schema';

    private bool $isComplete = false;

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed> the attributes the table has a column for
     */
    public function storable(string $table, array $attributes): array
    {
        // Not read from the table itself: PostgreSQL waits for a lock on it to describe its columns,
        // and the outcome of a purge must not wait behind the lock that stopped the purge.
        $this->isComplete = $this->isComplete
            || DB::table(config()->string('database.migrations.table'))->where('migration', self::ADOPTION_MIGRATION)->exists();

        return $this->isComplete ? $attributes : array_intersect_key($attributes, array_flip(Schema::getColumnListing($table)));
    }
}
