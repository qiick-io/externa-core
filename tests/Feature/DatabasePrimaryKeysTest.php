<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Managed MySQL (Laravel Cloud, DigitalOcean) sets sql_require_primary_key, which refuses to
 * create or alter a table without a primary key. The upgrade path with the variable on is
 * rehearsed in tests/Upgrade; this checks the schema a fresh install ends with.
 */

/**
 * @return list<string>
 */
function tablesWithoutPrimaryKey(): array
{
    // The connection's own schema only: MySQL and MariaDB list every database otherwise.
    return collect(Schema::getTableListing(Schema::getCurrentSchemaListing(), schemaQualified: false))
        ->reject(fn (string $table): bool => collect(Schema::getIndexes($table))->contains('primary', true))
        ->values()
        ->all();
}

it('gives every table of a fresh install a primary key', function (): void {
    expect(tablesWithoutPrimaryKey())->toBe([]);
});

it('reports a table without a primary key', function (): void {
    Schema::create('keyless_probe', function (Blueprint $table): void {
        $table->unsignedBigInteger('left_id');
        $table->unsignedBigInteger('right_id');
        $table->unique(['left_id', 'right_id']);
    });

    expect(tablesWithoutPrimaryKey())->toBe(['keyless_probe']);
});

it('keys the former unique-only tables on their unique columns', function (): void {
    $indexes = fn (string $table): array => collect(Schema::getIndexes($table))
        ->filter(fn (array $index): bool => $index['primary'] || $index['unique'])
        ->map(fn (array $index): array => [$index['primary'] ? 'primary' : 'unique', $index['columns']])
        ->values()
        ->all();

    expect($indexes('user_group_user'))->toBe([['primary', ['user_group_id', 'user_id']]])
        ->and($indexes('user_group_role'))->toBe([['primary', ['user_group_id', 'role_id']]])
        ->and($indexes('taggables'))->toBe([['primary', ['tag_id', 'taggable_id', 'taggable_type']]]);
});
