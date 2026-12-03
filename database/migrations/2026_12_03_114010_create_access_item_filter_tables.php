<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Stores typed facts from the EAV data and immutable condition operands for Access grants. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('access_item_detail_values')) {
            Schema::create('access_item_detail_values', function (Blueprint $table): void {
                $table->unsignedBigInteger('item_id');
                $table->unsignedBigInteger('field_id');
                $table->unsignedBigInteger('anchor_value_id')->unique();
                $table->string('value_kind', 8);
                $table->boolean('is_empty');
                $table->boolean('has_nested_values');
                $table->boolean('boolean_value')->nullable();
                $table->text('text_value')->nullable();
                $table->primary(['item_id', 'field_id']);
                $table->foreign('anchor_value_id', 'item_detail_anchor_foreign')->references('id')->on('collections_items_values')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('access_item_detail_members')) {
            Schema::create('access_item_detail_members', function (Blueprint $table): void {
                $table->unsignedBigInteger('anchor_value_id');
                $table->unsignedInteger('position');
                $table->text('text_value');
                $table->primary(['anchor_value_id', 'position']);
                $table->foreign('anchor_value_id', 'item_detail_members_anchor_foreign')->references('anchor_value_id')->on('access_item_detail_values')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('access_item_filters')) {
            Schema::create('access_item_filters', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->unsignedBigInteger('collection_id')->index();
                $table->unsignedInteger('condition_count');
                $table->string('digest', 64)->unique();
            });
        }

        if (! Schema::hasTable('access_item_filter_conditions')) {
            Schema::create('access_item_filter_conditions', function (Blueprint $table): void {
                $table->uuid('filter_id');
                $table->unsignedInteger('position');
                $table->unsignedBigInteger('field_id');
                $table->string('field_name');
                $table->string('operator', 16);
                $table->boolean('is_null_match');
                $table->boolean('can_match_array_members');
                $table->boolean('boolean_value')->nullable();
                $table->text('text_value');
                $table->primary(['filter_id', 'position']);
                $table->foreign('filter_id', 'item_filter_conditions_filter_foreign')->references('id')->on('access_item_filters')->cascadeOnDelete();
            });
        }

        $this->createViews();
    }

    private function createViews(): void
    {
        DB::statement('DROP VIEW IF EXISTS access_item_filter_witnesses');
        DB::statement('DROP VIEW IF EXISTS access_item_filter_matches');
        DB::statement('DROP VIEW IF EXISTS access_item_detail_filter_matches');
        DB::statement('DROP VIEW IF EXISTS access_complete_item_filters');
        DB::statement(<<<'SQL'
            CREATE VIEW access_complete_item_filters AS
            SELECT item_filter.id, item_filter.condition_count
            FROM access_item_filters item_filter
            JOIN access_item_filter_conditions item_condition ON item_condition.filter_id = item_filter.id
            GROUP BY item_filter.id, item_filter.condition_count
            HAVING COUNT(*) = item_filter.condition_count
            SQL);

        $driver = DB::getDriverName();
        $actual = match ($driver) {
            'pgsql' => "(list_value.value #>> '{}')",
            'sqlite' => "json_extract(list_value.value, '$')",
            default => 'JSON_UNQUOTE(list_value.value)',
        };
        // A SQLite JSON scalar must compare to text with no column affinity, as it does to a bound operand.
        $expected = $driver === 'sqlite' ? 'substr(detail_match.expected_text, 1)' : 'detail_match.expected_text';
        $scalarMatch = $this->exactText('detail_value.text_value', $driver);
        $memberMatch = $this->exactText('detail_member.text_value', $driver);

        DB::statement(<<<SQL
            CREATE VIEW access_item_detail_filter_matches AS
            SELECT item_condition.filter_id, item_condition.position AS condition_position, item.id AS item_id,
                   item_condition.field_id, item_condition.operator, item_condition.text_value AS expected_text,
                   filter_field.translatable
            FROM access_item_filter_conditions item_condition
            JOIN access_item_filters item_filter ON item_filter.id = item_condition.filter_id
            JOIN collections_fields filter_field ON filter_field.id = item_condition.field_id
                AND filter_field.name = item_condition.field_name AND filter_field.collection_id = item_filter.collection_id
            JOIN collections_items item ON item.collection_id = item_filter.collection_id
            LEFT JOIN access_item_detail_values detail_value ON detail_value.item_id = item.id AND detail_value.field_id = filter_field.id
            WHERE (detail_value.anchor_value_id IS NOT NULL OR NOT EXISTS (
                    SELECT 1 FROM collections_items_values value_presence
                    WHERE value_presence.item_id = item.id AND value_presence.field_id = filter_field.id
                ))
                AND CASE item_condition.operator
                    WHEN 'empty' THEN CASE WHEN COALESCE(detail_value.is_empty, TRUE) THEN 1 ELSE 0 END
                    WHEN 'not_empty' THEN CASE WHEN COALESCE(detail_value.is_empty, TRUE) THEN 0 ELSE 1 END
                    WHEN 'equals' THEN 1
                    WHEN 'not_equals' THEN 0
                END = CASE
                    WHEN item_condition.operator IN ('empty', 'not_empty') THEN 1
                    WHEN detail_value.value_kind IS NULL OR detail_value.value_kind = 'null'
                        THEN CASE WHEN item_condition.is_null_match THEN 1 ELSE 0 END
                    WHEN detail_value.value_kind = 'array' THEN CASE
                        WHEN NOT item_condition.can_match_array_members THEN 0
                        WHEN detail_value.has_nested_values THEN NULL
                        WHEN EXISTS (
                            SELECT 1 FROM access_item_detail_members detail_member
                            WHERE detail_member.anchor_value_id = detail_value.anchor_value_id AND {$memberMatch}
                        ) THEN 1 ELSE 0 END
                    WHEN detail_value.boolean_value IS NOT NULL AND item_condition.boolean_value IS NOT NULL
                        THEN CASE WHEN detail_value.boolean_value = item_condition.boolean_value THEN 1 ELSE 0 END
                    ELSE CASE WHEN {$scalarMatch} THEN 1 ELSE 0 END
                END
            SQL);

        DB::statement(<<<SQL
            CREATE VIEW access_item_filter_matches AS
            SELECT detail_match.filter_id, detail_match.condition_position, detail_match.item_id,
                CASE WHEN detail_match.translatable AND detail_match.operator IN ('equals', 'not_equals')
                    THEN list_value.locale ELSE NULL END AS locale
            FROM access_item_detail_filter_matches detail_match
            LEFT JOIN collections_items_values list_value ON list_value.item_id = detail_match.item_id
                AND list_value.field_id = detail_match.field_id AND list_value.position = 0
                AND ((detail_match.translatable AND list_value.locale IS NOT NULL)
                    OR (NOT detail_match.translatable AND list_value.locale IS NULL))
            WHERE CASE detail_match.operator
                WHEN 'equals' THEN {$actual} = {$expected}
                WHEN 'not_equals' THEN {$actual} <> {$expected} OR NOT EXISTS (
                    SELECT 1 FROM collections_items_values value_presence WHERE value_presence.item_id = detail_match.item_id
                        AND value_presence.field_id = detail_match.field_id
                )
                WHEN 'empty' THEN NOT EXISTS (
                    SELECT 1 FROM collections_items_values value_presence WHERE value_presence.item_id = detail_match.item_id
                        AND value_presence.field_id = detail_match.field_id
                )
                WHEN 'not_empty' THEN EXISTS (
                    SELECT 1 FROM collections_items_values value_presence WHERE value_presence.item_id = detail_match.item_id
                        AND value_presence.field_id = detail_match.field_id
                )
            END
            SQL);

        DB::statement(<<<'SQL'
            CREATE VIEW access_item_filter_witnesses AS
            SELECT DISTINCT candidate.filter_id, candidate.item_id, candidate.locale
            FROM access_item_filter_matches candidate
            JOIN access_complete_item_filters item_filter ON item_filter.id = candidate.filter_id
            WHERE item_filter.condition_count = (
                SELECT COUNT(DISTINCT matched.condition_position) FROM access_item_filter_matches matched
                WHERE matched.filter_id = candidate.filter_id AND matched.item_id = candidate.item_id
                    AND (matched.locale IS NULL OR matched.locale = candidate.locale)
            )
            SQL);
    }

    /** Detail text equality is byte-exact, including case and trailing spaces. */
    private function exactText(string $column, string $driver): string
    {
        return match ($driver) {
            'pgsql' => "{$column} COLLATE \"C\" = item_condition.text_value COLLATE \"C\"",
            'sqlite' => "{$column} COLLATE BINARY = item_condition.text_value COLLATE BINARY",
            default => "CAST({$column} AS BINARY) = CAST(item_condition.text_value AS BINARY)",
        };
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the typed item facts and grant operands on application rollback.');
    }
};
