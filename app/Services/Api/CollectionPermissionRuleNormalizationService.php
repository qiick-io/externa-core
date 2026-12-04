<?php

declare(strict_types=1);

namespace App\Services\Api;

/** Normalizes the field whitelist and item predicates stored in released collection ACL rows. */
final class CollectionPermissionRuleNormalizationService
{
    /**
     * @param  array<string, mixed>|null  $rules
     * @return array<string, array{read: bool, create: bool, update: bool}>
     */
    public function normalizeFields(?array $rules): array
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

        return $fields;
    }

    /**
     * Keep invalid conditions as denying leaves. Dropping one from a grant could broaden access.
     *
     * @return array{logic: string, rules: list<array{field: string, operator: string, value?: mixed}>}|null
     */
    public function normalizeItemFilter(mixed $filter): ?array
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
}
