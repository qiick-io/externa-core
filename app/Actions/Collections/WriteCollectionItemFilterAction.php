<?php

declare(strict_types=1);

namespace App\Actions\Collections;

use App\Models\Collection;
use App\Models\CollectionField;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\FieldConditionEvaluatorService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Publishes a validated immutable operand shared by the item and field grants. */
final readonly class WriteCollectionItemFilterAction
{
    public function __construct(private FieldConditionEvaluatorService $conditions) {}

    /**
     * The caller owns the grant-writer lock. The same collection and condition values reuse the operand.
     *
     * @param  list<mixed>  $rules
     */
    public function execute(Collection $collection, array $rules): string
    {
        $collection->loadMissing('fields');
        $conditions = [];

        foreach ($rules as $position => $rule) {
            $name = is_array($rule) ? ($rule['field'] ?? null) : null;
            $operator = is_array($rule) ? ($rule['operator'] ?? null) : null;
            $expected = $rule['value'] ?? null;
            $field = is_string($name) ? $collection->fields->firstWhere('name', $name) : null;

            if (! $field instanceof CollectionField || $field->type->isNoData()
                || in_array($name, CollectionItemQueryService::SYSTEM_FILTER_COLUMNS, true)
                || ! is_string($operator) || ! array_key_exists($operator, CollectionItemQueryService::PERMISSION_OPERATOR_MAP)
                || (! is_scalar($expected) && $expected !== null)) {
                throw new RuntimeException("Collection {$collection->slug}: role filter condition ".($position + 1).' must reference a supported field and scalar operand.');
            }

            $conditions[] = [
                'position' => $position,
                'field_id' => $field->id,
                'field_name' => $field->name,
                'operator' => $operator,
                'is_null_match' => $expected === null || $expected === '',
                'can_match_array_members' => is_string($expected) || is_numeric($expected),
                'boolean_value' => $this->conditions->asLooseBoolean($expected),
                'text_value' => (string) $expected,
            ];
        }

        if ($conditions === []) {
            throw new RuntimeException('An unrestricted item filter must omit the filter operand.');
        }

        $digest = hash('sha256', json_encode([$collection->id, $conditions], JSON_THROW_ON_ERROR));
        $existing = DB::table('access_item_filters')->where('digest', $digest)->value('id');

        if (is_string($existing)) {
            return $existing;
        }

        $filterId = (string) Str::uuid7();
        DB::table('access_item_filters')->insert([
            'id' => $filterId, 'collection_id' => $collection->id, 'condition_count' => count($conditions), 'digest' => $digest,
        ]);
        DB::table('access_item_filter_conditions')->insert(array_map(fn (array $condition): array => ['filter_id' => $filterId, ...$condition], $conditions));

        return $filterId;
    }
}
