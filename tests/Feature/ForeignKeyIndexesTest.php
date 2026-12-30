<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** @return list<string> foreign keys whose columns lead no index of their table */
function foreignKeysWithoutIndex(): array
{
    return collect(Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false))
        ->flatMap(function (string $table): array {
            $indexes = array_column(Schema::getIndexes($table), 'columns');

            return collect(Schema::getForeignKeys($table))->pluck('columns')
                ->reject(fn (array $columns): bool => collect($indexes)->contains(
                    fn (array $indexed): bool => array_slice($indexed, 0, count($columns)) === $columns,
                ))
                ->map(fn (array $columns): string => $table.'('.implode(', ', $columns).')')
                ->all();
        })
        ->values()
        ->all();
}

it('serves every foreign key with an index', function (): void {
    expect(foreignKeysWithoutIndex())->toBe([]);
});

it('adds the missing indexes again after a rollback or an interrupted run', function (): void {
    $migration = require database_path('migrations/2026_12_26_000000_index_foreign_keys.php');

    $migration->down();
    expect(foreignKeysWithoutIndex())->when(
        in_array(DB::getDriverName(), ['sqlite', 'pgsql'], true),
        fn ($missing) => $missing->toHaveCount(32),
    );

    Schema::table('files', fn ($table) => $table->index('current_version_id', 'interrupted_run'));
    $migration->up();
    $migration->up();

    expect(foreignKeysWithoutIndex())->toBe([]);
})->skip(fn (): bool => in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), 'A DDL statement commits the test transaction.');
