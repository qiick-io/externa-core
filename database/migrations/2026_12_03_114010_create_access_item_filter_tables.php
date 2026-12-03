<?php

declare(strict_types=1);

use App\Exceptions\IrreversibleMigrationException;
use App\Services\Collections\CollectionRoleConditionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Stores immutable role filter operands and exposes live item witnesses to Access. */
return new class extends Migration
{
    public function up(): void
    {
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
                $table->unsignedBigInteger('field_id')->nullable();
                $table->string('field_name')->nullable();
                $table->string('field_type')->nullable();
                $table->string('operator', 16);
                $table->string('value_kind', 8)->nullable();
                $table->boolean('has_array_storage');
                $table->text('operand')->nullable();
                $table->primary(['filter_id', 'position']);
                $table->foreign('filter_id', 'item_filter_conditions_filter_foreign')->references('id')->on('access_item_filters')->cascadeOnDelete();
            });
        }

        $this->createViews(app(CollectionRoleConditionService::class));
    }

    /** Keep empty or incomplete operands from becoming unrestricted grants. */
    private function createViews(CollectionRoleConditionService $conditions): void
    {
        DB::statement('DROP VIEW IF EXISTS access_item_filter_witnesses');
        DB::statement('DROP VIEW IF EXISTS access_item_filter_matches');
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
        $fieldName = $conditions->exactTextSql($driver, 'filter_field.name');
        $conditionFieldName = $conditions->exactTextSql($driver, 'item_condition.field_name');
        $storageAllowsMultiple = $this->allowsMultipleSql($driver, $conditions);
        $accepted = $this->acceptedValueSql($driver, $conditions);

        DB::statement(<<<SQL
            CREATE VIEW access_item_filter_matches AS
            SELECT DISTINCT item_condition.filter_id, item_condition.position AS condition_position, item.id AS item_id, primary_value.locale
            FROM access_item_filter_conditions item_condition
            JOIN access_item_filters item_filter ON item_filter.id = item_condition.filter_id
            JOIN collections_fields filter_field ON filter_field.id = item_condition.field_id
                AND {$fieldName} = {$conditionFieldName} AND filter_field.collection_id = item_filter.collection_id
                AND filter_field.type = item_condition.field_type
            JOIN collections_items item ON item.collection_id = item_filter.collection_id
            LEFT JOIN collections_items_values primary_value ON item_condition.operator <> 'empty'
                AND primary_value.item_id = item.id AND primary_value.field_id = filter_field.id AND primary_value.position = 0
                AND ((filter_field.translatable AND primary_value.locale IS NOT NULL)
                    OR (NOT filter_field.translatable AND primary_value.locale IS NULL))
            WHERE CASE WHEN item_condition.operator = 'empty' OR primary_value.id IS NOT NULL THEN 1 ELSE 0 END = 1
                AND NOT EXISTS (
                    SELECT 1 FROM collections_items_values role_values
                    WHERE role_values.item_id = item.id AND role_values.field_id = filter_field.id
                        AND CASE WHEN item_condition.operator <> 'empty'
                            AND ({$accepted})
                            AND ((filter_field.translatable AND role_values.locale IS NOT NULL)
                                OR (NOT filter_field.translatable AND role_values.locale IS NULL))
                            AND (role_values.position = 0 OR ({$storageAllowsMultiple}))
                        THEN 0 ELSE 1 END = 1
                )
            SQL);

        $matchedLocale = $conditions->exactTextSql($driver, 'matched.locale');
        $candidateLocale = $conditions->exactTextSql($driver, 'candidate.locale');
        $localeColumn = $driver === 'sqlite' ? 'candidate.locale' : $candidateLocale;

        DB::statement(<<<SQL
            CREATE VIEW access_item_filter_witnesses AS
            SELECT DISTINCT candidate.filter_id, candidate.item_id, {$localeColumn} AS locale
            FROM access_item_filter_matches candidate
            JOIN access_complete_item_filters item_filter ON item_filter.id = candidate.filter_id
            WHERE item_filter.condition_count = (
                SELECT COUNT(DISTINCT matched.condition_position) FROM access_item_filter_matches matched
                WHERE matched.filter_id = candidate.filter_id AND matched.item_id = candidate.item_id
                    AND (matched.locale IS NULL OR {$matchedLocale} = {$candidateLocale})
            )
            SQL);
    }

    /** @return literal-string All positions and locales must agree on each comparison. */
    private function acceptedValueSql(string $driver, CollectionRoleConditionService $conditions): string
    {
        $branches = [];

        foreach (['text', 'boolean', 'number', 'id', 'object'] as $kind) {
            $validValue = $conditions->validValueSql($driver, $kind);
            $matches = "item_condition.operator = 'not_empty'";

            if ($kind !== 'object') {
                [$actual, $expected] = $conditions->comparisonSql($driver, $kind, 'item_condition.operand');
                $matches .= " OR (item_condition.operand IS NOT NULL AND CASE item_condition.operator
                        WHEN 'equals' THEN {$actual} = {$expected}
                        WHEN 'not_equals' THEN {$actual} <> {$expected}
                    END)";
            }

            $branches[] = "WHEN '{$kind}' THEN CASE WHEN {$validValue} AND ({$matches}) THEN 1 ELSE 0 END";
        }

        return '(CASE item_condition.value_kind '.implode(' ', $branches).' ELSE 0 END) = 1';
    }

    /** @return literal-string Image and files cardinality can change after the filter is written. */
    private function allowsMultipleSql(string $driver, CollectionRoleConditionService $conditions): string
    {
        $flag = match ($driver) {
            'pgsql' => "(filter_field.settings -> 'allow_multiple')::text",
            'sqlite' => "CASE WHEN json_valid(filter_field.settings) THEN filter_field.settings -> '$.allow_multiple' END",
            default => "CAST(JSON_EXTRACT(filter_field.settings, '$.allow_multiple') AS CHAR)",
        };

        $exactFlag = $conditions->exactTextSql($driver, $flag);
        $enabled = array_map(fn (string $value): string => $conditions->exactTextSql($driver, $value), [
            "'true'", "'1'", "'\"1\"'", "'\"true\"'", "'\"on\"'",
        ]);
        $enabledList = implode(', ', $enabled);

        return "CASE filter_field.type
            WHEN 'image' THEN CASE WHEN {$exactFlag} IN ({$enabledList}) THEN 1 ELSE 0 END
            WHEN 'files' THEN CASE WHEN {$flag} IS NULL OR {$exactFlag} IN ({$enabledList}) THEN 1 ELSE 0 END
            ELSE CASE WHEN item_condition.has_array_storage THEN 1 ELSE 0 END
        END = 1";
    }

    public function down(): void
    {
        throw new IrreversibleMigrationException('Keep the typed item filter operands on application rollback.');
    }
};
