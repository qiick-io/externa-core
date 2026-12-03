<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Models\CollectionItem;
use Illuminate\Support\Facades\DB;

/** Publishes typed detail values from the same assembled values used by the released evaluator. */
final readonly class CollectionItemDetailValuesService
{
    public function __construct(
        private CollectionItemValuesAssemblerService $assembler,
        private FieldConditionEvaluatorService $conditions,
    ) {}

    /**
     * The caller owns the item write transaction. Each projection references a live EAV row,
     * so replacing the published values invalidates the previous projection even during rollback.
     */
    public function sync(CollectionItem $item): void
    {
        $values = $this->assembler->assemble($item);
        $anchors = $item->fieldValues->groupBy('field_id')->map(fn ($rows) => $rows->min('id'));
        $fields = $item->collection?->fields;
        $valueRows = [];
        $memberRows = [];

        foreach ($fields ?? [] as $field) {
            $anchor = $anchors->get($field->id);

            if ($anchor === null) {
                continue;
            }

            $value = $values[$field->name] ?? null;
            $isArray = is_array($value);
            $valueRows[] = [
                'item_id' => $item->id,
                'field_id' => $field->id,
                'anchor_value_id' => $anchor,
                'value_kind' => $isArray ? 'array' : ($value === null ? 'null' : 'scalar'),
                'is_empty' => $this->conditions->isEmpty($value),
                'has_nested_values' => $isArray && array_any($value, static fn (mixed $member): bool => is_array($member)),
                'boolean_value' => $this->conditions->asLooseBoolean($value),
                'text_value' => is_scalar($value) ? (string) $value : null,
            ];

            if ($isArray) {
                foreach (array_values($value) as $position => $member) {
                    if (is_scalar($member) || $member === null) {
                        $memberRows[] = ['anchor_value_id' => $anchor, 'position' => $position, 'text_value' => (string) $member];
                    }
                }
            }
        }

        DB::table('access_item_detail_values')->where('item_id', $item->id)->delete();

        foreach (array_chunk($valueRows, 100) as $batch) {
            DB::table('access_item_detail_values')->insert($batch);
        }

        foreach (array_chunk($memberRows, 250) as $batch) {
            DB::table('access_item_detail_members')->insert($batch);
        }
    }
}
