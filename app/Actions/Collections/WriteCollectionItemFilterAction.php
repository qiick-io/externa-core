<?php

declare(strict_types=1);

namespace App\Actions\Collections;

use App\Services\Collections\CollectionRoleConditionService;
use Database\Migrations\Support\ReleasedCollectionFieldSnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Publishes a validated immutable operand shared by the item and field grants. */
final readonly class WriteCollectionItemFilterAction
{
    public function __construct(private CollectionRoleConditionService $conditions) {}

    /**
     * The caller owns the grant-writer lock. The same collection and condition values reuse the operand.
     *
     * @param  list<mixed>  $rules
     */
    public function execute(int $collectionId, array $rules): string
    {
        $fields = ReleasedCollectionFieldSnapshot::query()->where('collection_id', $collectionId)->orderBy('sort_order')->get()->keyBy('name');
        $conditions = [];

        foreach ($rules as $position => $rule) {
            $name = is_array($rule) ? ($rule['field'] ?? null) : null;
            $operator = is_array($rule) ? ($rule['operator'] ?? null) : null;
            $field = is_string($name) ? $fields->get($name) : null;
            $isSupported = $field instanceof ReleasedCollectionFieldSnapshot && ! $field->type->isNoData()
                && in_array($operator, ['equals', 'not_equals', 'empty', 'not_empty'], true);
            $kind = $isSupported ? $this->conditions->valueKind($field->type) : null;
            $operand = $kind !== null && in_array($operator, ['equals', 'not_equals'], true)
                ? $this->conditions->normalizeOperand(DB::getDriverName(), $kind, $rule['value'] ?? null)
                : null;

            $conditions[] = [
                'position' => $position,
                'field_id' => $isSupported ? $field->id : null,
                'field_name' => $isSupported ? $field->name : null,
                'field_type' => $isSupported ? $field->type->value : null,
                'operator' => $isSupported ? $operator : 'denied',
                'value_kind' => $kind,
                'has_array_storage' => $isSupported && $field->hasArrayStorage(),
                'operand' => $operand === null || $kind === 'text' ? $operand : json_encode($operand, JSON_THROW_ON_ERROR),
            ];
        }

        if ($conditions === []) {
            throw new RuntimeException('An unrestricted item filter must omit the filter operand.');
        }

        $digest = hash('sha256', json_encode([$collectionId, $conditions], JSON_THROW_ON_ERROR));
        $existing = DB::table('access_item_filters')->where('digest', $digest)->value('id');

        if (is_string($existing)) {
            return $existing;
        }

        $filterId = (string) Str::uuid7();
        DB::table('access_item_filters')->insert([
            'id' => $filterId, 'collection_id' => $collectionId, 'condition_count' => count($conditions), 'digest' => $digest,
        ]);
        DB::table('access_item_filter_conditions')->insert(array_map(fn (array $condition): array => ['filter_id' => $filterId, ...$condition], $conditions));

        return $filterId;
    }
}
