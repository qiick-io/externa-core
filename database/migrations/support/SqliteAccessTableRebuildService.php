<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Copies an Access table into its shadow without changing values, indexes or triggers. */
final class SqliteAccessTableRebuildService
{
    /** @param list<string> $columns */
    public function replace(string $tableName, array $columns, ?string $droppedIndex = null): void
    {
        $indexesAndTriggers = DB::table('sqlite_master')->where('tbl_name', $tableName)
            ->whereIn('type', ['index', 'trigger'])->whereNotNull('sql')->orderBy('type')->get(['name', 'sql']);
        $sequence = DB::table('sqlite_sequence')->where('name', $tableName)->value('seq');
        $shadowName = 'access_rebuild_'.$tableName;

        if (array_diff(Schema::getColumnListing($tableName), $columns) !== []) {
            throw new RuntimeException("The {$tableName} table has unexpected columns. Review the rebuild before proceeding.");
        }

        $before = DB::table($tableName);
        $after = DB::table($shadowName);
        $after->insertUsing($columns, (clone $before)->select($columns));

        if ($before->count() !== $after->count()
            || $this->hasSqliteRowDifferences($tableName, $shadowName, $columns)
            || $this->hasSqliteRowDifferences($shadowName, $tableName, $columns)) {
            throw new RuntimeException("Copied rows differ from the original {$tableName} rows.");
        }

        Schema::drop($tableName);
        Schema::rename($shadowName, $tableName);

        if ($sequence !== null) {
            $currentSequence = DB::table('sqlite_sequence')->where('name', $tableName)->value('seq');

            if ($currentSequence === null || (int) $currentSequence < (int) $sequence) {
                DB::table('sqlite_sequence')->updateOrInsert(['name' => $tableName], ['seq' => $sequence]);
            }
        }

        foreach ($indexesAndTriggers as $definition) {
            if ($definition->name !== $droppedIndex) {
                DB::unprepared((string) $definition->sql);
            }
        }
    }

    /** @param list<string> $columns */
    private function hasSqliteRowDifferences(string $tableName, string $comparedTable, array $columns): bool
    {
        return DB::table($tableName, 'source_rows')->whereNotExists(function (Builder $comparison) use ($comparedTable, $columns): void {
            $comparison->from($comparedTable, 'copied_rows');

            foreach ($columns as $column) {
                $comparison->whereRaw('"copied_rows"."'.$column.'" IS "source_rows"."'.$column.'"');
            }
        })->exists();
    }
}
