<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\CollectionPermissionActionEnum;
use App\Models\Collection;
use App\Services\Collections\CollectionItemQueryService;

/**
 * Normalize and evaluate collection_permissions.rules (field ACL + item_filter).
 *
 * Shape:
 * {
 *   "fields": { "title": { "read": true, "create": true, "update": false } },
 *   "item_filter": { "logic": "and", "rules": [{ "field": "status", "operator": "equals", "value": "published" }] }
 * }
 *
 * Absent/empty fields map = all fields allowed. Absent/empty item_filter = all items match.
 */
class CollectionPermissionRulesService
{
    public function __construct(
        private CollectionItemQueryService $itemQueryService,
    ) {}

    /**
     * @param  array<string, mixed>|null  $rules
     * @return array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array{logic: string, rules: list<array{field: string, operator: string, value?: mixed}>}|null}
     */
    public function normalize(?array $rules): array
    {
        $fields = [];
        $rawFields = is_array($rules) ? ($rules['fields'] ?? null) : null;

        if (is_array($rawFields)) {
            foreach ($rawFields as $name => $flags) {
                if (! is_string($name) || trim($name) === '' || ! is_array($flags)) {
                    continue;
                }

                $fields[trim($name)] = [
                    'read' => (bool) ($flags['read'] ?? false),
                    'create' => (bool) ($flags['create'] ?? false),
                    'update' => (bool) ($flags['update'] ?? false),
                ];
            }
        }

        return [
            'fields' => $fields,
            'item_filter' => $this->normalizeItemFilter($rules['item_filter'] ?? null),
        ];
    }

    /**
     * Keep invalid conditions as denying leaves. Dropping one from a grant could broaden access.
     *
     * @return array{logic: string, rules: list<array{field: string, operator: string, value?: mixed}>}|null
     */
    private function normalizeItemFilter(mixed $filter): ?array
    {
        if ($filter === null || $filter === []) {
            return null;
        }

        $conditions = is_array($filter) ? ($filter['rules'] ?? null) : null;
        if ($conditions === []) {
            return null;
        }

        $rules = [];
        foreach (is_array($conditions) ? $conditions : [null] as $condition) {
            $field = is_array($condition) ? ($condition['field'] ?? null) : null;
            $operator = is_array($condition) ? ($condition['operator'] ?? null) : null;
            $entry = [
                'field' => is_string($field) ? trim($field) : '',
                'operator' => is_string($operator) ? $operator : '',
            ];
            if (! in_array($operator, ['empty', 'not_empty'], true)) {
                $entry['value'] = is_array($condition) ? ($condition['value'] ?? null) : null;
            }

            $rules[] = $entry;
        }

        $logic = is_array($filter) ? ($filter['logic'] ?? null) : null;

        return ['logic' => is_string($logic) && strtolower($logic) === 'or' ? 'or' : 'and', 'rules' => $rules];
    }

    /**
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $normalized
     */
    public function isFieldAllowed(array $normalized, string $fieldName, string $operation): bool
    {
        $fields = $normalized['fields'];

        // ponytail: empty map = unrestricted (backward compatible with null rules)
        if ($fields === []) {
            return true;
        }

        if (! isset($fields[$fieldName])) {
            return false;
        }

        return (bool) ($fields[$fieldName][$operation] ?? false);
    }

    /**
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $normalized
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function stripUnreadableFields(array $normalized, array $data): array
    {
        if ($normalized['fields'] === []) {
            return $data;
        }

        $out = [];
        foreach ($data as $key => $value) {
            if (! is_string($key)) {
                continue;
            }
            if ($this->isFieldAllowed($normalized, $key, 'read')) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * Reject write payload keys that are not writable for create|update.
     *
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $normalized
     * @param  array<string, mixed>  $data
     * @return list<string> Denied field names
     */
    public function deniedWriteFields(array $normalized, array $data, string $operation): array
    {
        if ($normalized['fields'] === [] || ! in_array($operation, ['create', 'update'], true)) {
            return [];
        }

        $denied = [];
        foreach (array_keys($data) as $key) {
            if (! is_string($key)) {
                continue;
            }
            if (! $this->isFieldAllowed($normalized, $key, $operation)) {
                $denied[] = $key;
            }
        }

        return $denied;
    }

    /**
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $normalized
     * @param  array<string, mixed>  $data
     */
    public function isMatchingItem(array $normalized, Collection $collection, array $data, string $locale): bool
    {
        return $this->isMatchingMergedItem($normalized, $collection, $data, $locale);
    }

    /**
     * Keep only the field flag the action uses, so rules resolved for one action say nothing about
     * another. Deleting has no field flag: only the item filter limits it.
     *
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $normalized
     * @return array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}
     */
    public function forAction(array $normalized, ?CollectionPermissionActionEnum $action): array
    {
        if ($action === CollectionPermissionActionEnum::Delete) {
            return ['fields' => [], 'item_filter' => $normalized['item_filter']];
        }

        if ($action !== null) {
            foreach ($normalized['fields'] as $name => $flags) {
                $normalized['fields'][$name] = [
                    'read' => $flags['read'] && $action === CollectionPermissionActionEnum::Read,
                    'create' => $flags['create'] && $action === CollectionPermissionActionEnum::Create,
                    'update' => $flags['update'] && $action === CollectionPermissionActionEnum::Update,
                ];
            }
        }

        return $normalized;
    }

    /**
     * Merge multiple normalized rule sets (OR across roles — most permissive).
     *
     * @param  list<array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}>  $sets
     * @return array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}|null
     *                                                                                                                                  null when no sets (caller treats as unrestricted); empty fields + null filter when any set is unrestricted
     */
    public function merge(array $sets): ?array
    {
        if ($sets === []) {
            return null;
        }

        $anyUnrestrictedFields = false;
        $anyUnrestrictedItems = false;
        $mergedFields = [];
        $filterSets = [];

        foreach ($sets as $set) {
            if ($set['fields'] === []) {
                $anyUnrestrictedFields = true;
            } else {
                foreach ($set['fields'] as $name => $flags) {
                    $mergedFields[$name] = [
                        'read' => (bool) (($mergedFields[$name]['read'] ?? false) || ($flags['read'] ?? false)),
                        'create' => (bool) (($mergedFields[$name]['create'] ?? false) || ($flags['create'] ?? false)),
                        'update' => (bool) (($mergedFields[$name]['update'] ?? false) || ($flags['update'] ?? false)),
                    ];
                }
            }

            if ($set['item_filter'] === null) {
                $anyUnrestrictedItems = true;

                continue;
            }

            $filterSets[] = $set['item_filter'];
        }

        // Any role with unrestricted item_filter → no filter
        $itemFilter = null;
        if (! $anyUnrestrictedItems && $filterSets !== []) {
            // ponytail: OR filters by keeping first non-null as primary AND-set is wrong for multi-role;
            // store as synthetic OR by evaluating any-match at runtime via itemMatchesAny helper instead.
            // For storage we keep the first filter and expose matchesAny separately.
            $itemFilter = $filterSets[0];
            if (count($filterSets) > 1) {
                // Encode multi-role OR as special meta; evaluator uses matchesAnyFilters
                $itemFilter = ['_or' => $filterSets];
            }
        }

        return [
            'fields' => $anyUnrestrictedFields ? [] : $mergedFields,
            'item_filter' => $itemFilter,
        ];
    }

    /**
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $normalized
     * @param  array<string, mixed>  $data
     */
    public function isMatchingMergedItem(array $normalized, Collection $collection, array $data, string $locale): bool
    {
        return $this->itemQueryService->isMatchingPermissionDraft($collection, $normalized['item_filter'], $data, $locale);
    }

    /**
     * Detail and list reads use the same OR across grants and AND within each grant.
     * Keep conditions in order so multiple conditions on one field all survive.
     *
     * @param  array<string, mixed>|null  $itemFilter
     * @return list<list<mixed>>
     */
    public static function itemFilterRuleGroups(?array $itemFilter): array
    {
        $roleFilters = $itemFilter['_or'] ?? null;
        if (! is_array($roleFilters)) {
            return [self::filterRules($itemFilter ?? [])];
        }

        return array_values(array_map(self::filterRules(...), array_filter($roleFilters, 'is_array')));
    }

    /**
     * @param  array<mixed>  $itemFilter
     * @return list<mixed>
     */
    private static function filterRules(array $itemFilter): array
    {
        $rules = $itemFilter['rules'] ?? null;

        return is_array($rules) ? array_values($rules) : [];
    }
}
