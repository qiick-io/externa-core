<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Managed MySQL (Laravel Cloud, DigitalOcean) runs with sql_require_primary_key, which refuses to
 * create or alter a table without a primary key. Three 1.5.x tables only had a unique index, so
 * their unique index becomes the primary key, on the same columns in the same order.
 *
 * Lossless: every column of those unique indexes is NOT NULL, so the unique index already proved
 * that no two rows share the key; no row is deduplicated or rewritten.
 *
 * taggables keeps its pivot shape (tag_id plus the taggable morph), as Laravel's morphToMany
 * expects, rather than gaining an id column that nothing reads.
 *
 * The primary key is added before the unique index is dropped, so the table is never keyless
 * (MySQL checks after each ALTER) and the tag_id / user_group_id foreign keys always keep an index
 * that starts with their column. Dated before the first pending migration that alters these
 * tables, so a 1.5.x upgrade on such a server keys them before anything else changes them.
 *
 * A fresh install never reaches the ALTER: the two create migrations declare the same primary
 * key (their one released edit, so they run on managed MySQL), and a keyed table is skipped.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const PRIMARY_KEYS = [
        'user_group_user' => ['user_group_id', 'user_id'],
        'user_group_role' => ['user_group_id', 'role_id'],
        'taggables' => ['tag_id', 'taggable_id', 'taggable_type'],
    ];

    public function up(): void
    {
        foreach (self::PRIMARY_KEYS as $tableName => $columns) {
            if (Schema::hasIndex($tableName, $columns, 'primary')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($columns): void {
                $table->primary($columns);
                $table->dropUnique($columns);
            });
        }
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the primary keys: managed MySQL refuses these tables without one.');
    }
};
