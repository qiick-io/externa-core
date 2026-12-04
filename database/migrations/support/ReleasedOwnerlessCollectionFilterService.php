<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/** Preserves the 1.6 item-filter decisions against the historical row and value tables. */
final class ReleasedOwnerlessCollectionFilterService
{
    /** @param Collection<string, \stdClass> $fields @param array<string, mixed>|null $filter */
    public function constrain(QueryBuilder $items, Collection $fields, ?array $filter, string $locale): void
    {
        if ($filter === null) {
            return;
        }

        $this->applyPermissionGroups($items, $fields, $filter, $locale, $items->getConnection()->getDriverName(),
            fn (\stdClass $field): QueryBuilder => $items->newQuery()->from('collections_items_values', 'role_values')
                ->whereColumn('role_values.item_id', 'collections_items.id')->where('role_values.field_id', $field->id));
    }

    public static function hasNoData(string $type): bool
    {
        return in_array($type, ['group_accordion', 'group_detail', 'group_raw', 'group_tabs'], true);
    }

    private static function hasArrayStorage(\stdClass $field): bool
    {
        if ($field->type === 'image' || $field->type === 'files') {
            $settings = json_decode((string) $field->settings, true);
            $flag = array_key_exists('allow_multiple', (array) $settings)
                ? $settings['allow_multiple']
                : $field->type === 'files';

            return in_array($flag, [true, 1, '1', 'true', 'on'], true);
        }

        return in_array($field->type, ['multiselect', 'checkbox_group', 'checkbox_group_tree', 'tag', 'one_to_many', 'many_to_many', 'm2a', 'blocks'], true);
    }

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

    public function merge(array $sets): ?array
    {
        if ($sets === []) {
            return null;
        }

        $anyUnrestrictedFields = false;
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
                // unrestricted filter wins
                $filterSets = [];
                break;
            }

            $filterSets[] = $set['item_filter'];
        }

        // Any role with unrestricted item_filter → no filter
        $itemFilter = null;
        if ($filterSets !== []) {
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
     * Field ACL ∩ item_filter: empty fields map = unrestricted.
     *
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $a
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $b
     * @return array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}
     */
    public function intersect(array $a, array $b): array
    {
        $fieldsA = $a['fields'];
        $fieldsB = $b['fields'];

        if ($fieldsA === [] && $fieldsB === []) {
            $fields = [];
        } elseif ($fieldsA === []) {
            $fields = $fieldsB;
        } elseif ($fieldsB === []) {
            $fields = $fieldsA;
        } else {
            $fields = [];
            foreach (array_unique([...array_keys($fieldsA), ...array_keys($fieldsB)]) as $name) {
                $fa = $fieldsA[$name] ?? ['read' => false, 'create' => false, 'update' => false];
                $fb = $fieldsB[$name] ?? ['read' => false, 'create' => false, 'update' => false];
                $fields[$name] = [
                    'read' => $fa['read'] && $fb['read'],
                    'create' => $fa['create'] && $fb['create'],
                    'update' => $fa['update'] && $fb['update'],
                ];
            }
        }

        $keyFilter = $a['item_filter'];
        $ownerFilter = $b['item_filter'];

        // Keep the filters separate so an owner's OR across roles stays grouped.
        $itemFilter = $keyFilter !== null && $ownerFilter !== null && $keyFilter !== $ownerFilter
            ? ['_and' => [$keyFilter, $ownerFilter]]
            : ($keyFilter ?? $ownerFilter);

        return [
            'fields' => $fields,
            'item_filter' => $itemFilter,
        ];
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

    /**
     * @param  array<string, mixed>|null  $itemFilter
     * @param  callable(\stdClass): QueryBuilder  $rowsForField
     */
    private function applyPermissionGroups(
        QueryBuilder $query,
        Collection $fields,
        ?array $itemFilter,
        string $locale,
        string $driver,
        callable $rowsForField,
    ): void {
        if (is_array($itemFilter['_and'] ?? null)) {
            foreach ($itemFilter['_and'] as $candidate) {
                if (! is_array($candidate)) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                $this->applyPermissionGroups($query, $fields, $candidate, $locale, $driver, $rowsForField);
            }

            return;
        }

        $groups = self::itemFilterRuleGroups($itemFilter);
        if (in_array([], $groups, true)) {
            return;
        }

        if ($groups === [] || ! in_array($driver, ['sqlite', 'pgsql', 'mysql', 'mariadb'], true)) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (QueryBuilder $alternatives) use ($groups, $fields, $locale, $driver, $rowsForField): void {
            foreach ($groups as $rules) {
                $alternatives->orWhere(function (QueryBuilder $conditions) use ($rules, $fields, $locale, $driver, $rowsForField): void {
                    foreach ($rules as $rule) {
                        $fieldName = is_array($rule) ? ($rule['field'] ?? null) : null;
                        $field = is_string($fieldName) ? $fields->get($fieldName) : null;

                        if (! is_array($rule) || ! $field instanceof \stdClass || self::hasNoData($field->type)) {
                            $conditions->whereRaw('1 = 0');

                            return;
                        }

                        $rows = $rowsForField($field);
                        $this->applyPermissionCondition($conditions, $rows, $field, $rule, $locale, $driver);
                    }
                });
            }
        });
    }

    /**
     * Empty requires an absent field. Comparisons and not-empty require a valid value in the
     * primary slot and agreement across stored locales and positions. Legacy rules never
     * specified the scope of a comparison, so a missing primary slot or mixed result denies.
     *
     * @param  array<mixed>  $rule
     */
    private function applyPermissionCondition(QueryBuilder $query, QueryBuilder $rows, \stdClass $field, array $rule, string $locale, string $driver): void
    {
        $operator = $rule['operator'] ?? null;
        if ($operator === 'empty') {
            $query->whereNotExists($rows->selectRaw('1'));

            return;
        }

        $kind = $this->valueKind($field->type);
        $operand = $this->normalizeOperand($driver, $kind, $rule['value'] ?? null);
        if ($operator !== 'not_empty' && (! in_array($operator, ['equals', 'not_equals'], true) || $operand === null)) {
            $query->whereRaw('1 = 0');

            return;
        }

        $primary = (clone $rows)->selectRaw('1')->where('role_values.position', 0);
        if ($field->translatable) {
            $primary->whereRaw($this->exactTextSql($driver, 'role_values.locale').' = '.$this->exactTextSql($driver, '?'), [$locale]);
        } else {
            $primary->whereNull('role_values.locale');
        }

        $accepted = $this->validValueSql($driver, $kind);
        $bindings = [];

        if ($operator !== 'not_empty') {
            $comparison = $operator === 'equals' ? '=' : '<>';
            [$actualSql, $expectedSql] = $this->comparisonSql($driver, $kind, '?');
            $accepted .= " AND {$actualSql} {$comparison} {$expectedSql}";
            $bindings[] = $kind === 'text' ? $operand : json_encode($operand, JSON_THROW_ON_ERROR);
        }

        $accepted .= $field->translatable ? ' AND role_values.locale IS NOT NULL' : ' AND role_values.locale IS NULL';
        if (! self::hasArrayStorage($field)) {
            $accepted .= ' AND role_values.position = 0';
        }

        // SQL UNKNOWN (e.g. a malformed legacy value) must also reject the row.
        $contrary = $rows->selectRaw('1')->whereRaw("CASE WHEN {$accepted} THEN 0 ELSE 1 END = 1", $bindings);
        $query->whereExists($primary)->whereNotExists($contrary);
    }

    public function valueKind(string $type): string
    {
        return match ($type) {
            'boolean' => 'boolean',
            'number', 'slider' => 'number',
            'image', 'files', 'many_to_one' => 'id',
            'map', 'one_to_many', 'many_to_many', 'm2a', 'blocks' => 'object',
            default => 'text',
        };
    }

    public function normalizeOperand(string $driver, string $kind, mixed $operand): string|int|float|bool|null
    {
        if (is_string($operand) && str_contains($operand, "\0")) {
            return null;
        }

        $normalized = match ($kind) {
            'boolean' => match (is_string($operand) ? strtolower(trim($operand)) : $operand) {
                true, 1, 1.0, 'true', '1', 'on', 'yes' => true,
                false, 0, 0.0, 'false', '0', 'off', 'no' => false,
                default => null,
            },
            'number', 'id' => $this->normalizeNumber($kind, $operand),
            'text' => is_string($operand) && trim($operand, " \t\n\r\v\f") !== '' ? $operand : null,
            default => null,
        };

        // MariaDB stores JSON numbers as text and compares them as exact decimals.
        if ($driver === 'mariadb' && in_array($kind, ['number', 'id'], true) && $normalized !== null
            && preg_match('/^-?[0-9]{1,35}(\.[0-9]{1,30})?$/D', json_encode($normalized, JSON_THROW_ON_ERROR)) !== 1) {
            return null;
        }

        return $normalized;
    }

    private function normalizeNumber(string $kind, mixed $operand): int|float|null
    {
        if (! is_numeric($operand)) {
            return null;
        }

        $number = 0 + $operand;
        if (! is_finite($number)
            || (is_float($number) && abs($number) >= 9_007_199_254_740_992)
            || ($kind === 'id' && (! is_int($number) || $number < 1))
        ) {
            return null;
        }

        return $number;
    }

    /**
     * @return array{literal-string, literal-string} JSON type and unquoted value expressions
     */
    private function jsonExpressions(string $driver): array
    {
        return match ($driver) {
            'sqlite' => [
                // Older SQLite versions can truncate extracted strings at an embedded NUL.
                "CASE WHEN json_valid(role_values.value) AND instr(role_values.value, char(92) || 'u0000') = 0 THEN json_type(role_values.value) END",
                "CASE WHEN json_valid(role_values.value) THEN json_extract(role_values.value, '$') END",
            ],
            'pgsql' => ['jsonb_typeof(role_values.value)', "(role_values.value #>> '{}')"],
            default => ['LOWER(JSON_TYPE(role_values.value))', 'JSON_UNQUOTE(role_values.value)'],
        };
    }

    /**
     * @param  literal-string  $valueType
     * @return literal-string
     */
    private function typeCheckSql(string $driver, string $kind, string $valueType): string
    {
        $types = match ($kind) {
            'text' => $driver === 'sqlite' ? "'text'" : "'string'",
            'boolean' => $driver === 'sqlite' ? "'true', 'false'" : "'boolean'",
            'number' => match ($driver) {
                'sqlite' => "'integer', 'real'",
                'pgsql' => "'number'",
                default => "'integer', 'double', 'decimal', 'unsigned integer'",
            },
            'id' => $driver === 'pgsql' ? "'number'" : "'integer', 'unsigned integer'",
            default => "'object'",
        };

        return "{$valueType} IN ({$types})";
    }

    /** @return literal-string A stored value has the expected type and an unambiguous representation. */
    public function validValueSql(string $driver, string $kind): string
    {
        [$valueType, $textValue] = $this->jsonExpressions($driver);
        $accepted = $this->typeCheckSql($driver, $kind, $valueType);

        if ($kind === 'text') {
            // Whitespace-only stored text is ambiguous in legacy rules. Do not grant on it.
            $accepted .= match ($driver) {
                'sqlite' => " AND TRIM({$textValue}, char(9, 10, 11, 12, 13, 32)) <> ''",
                'pgsql' => " AND BTRIM({$textValue}, chr(9) || chr(10) || chr(11) || chr(12) || chr(13) || chr(32)) <> ''",
                default => " AND TRIM(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$textValue}, char(9), ''), char(10), ''), char(13), ''), char(11), ''), char(12), '')) <> ''",
            };
        }

        if ($kind === 'object') {
            $accepted .= match ($driver) {
                'sqlite' => ' AND EXISTS (SELECT 1 FROM json_each(CASE WHEN json_valid(role_values.value) THEN role_values.value END))',
                'pgsql' => " AND role_values.value <> '{}'::jsonb",
                default => ' AND JSON_LENGTH(role_values.value) > 0',
            };
        }

        if ($kind === 'id') {
            $accepted .= match ($driver) {
                'sqlite' => " AND {$textValue} > 0",
                'pgsql' => " AND {$textValue} ~ '^[1-9][0-9]*$'",
                default => " AND {$textValue} REGEXP '^[1-9][0-9]*$'",
            };
        }

        if ($driver === 'sqlite' && $kind === 'number') {
            $accepted .= " AND {$textValue} BETWEEN -1.7976931348623157e308 AND 1.7976931348623157e308";
        }

        if ($driver === 'mariadb' && in_array($kind, ['number', 'id'], true)) {
            $accepted .= " AND {$textValue} REGEXP '^-?[0-9]{1,35}([.][0-9]{1,30})?$'";
        }

        return $accepted;
    }

    /**
     * Compare values without implicit SQL coercion or collation.
     *
     * @param  literal-string  $operandSql  The unquoted text operand or a normalized JSON scalar.
     * @return array{literal-string, literal-string}
     */
    public function comparisonSql(string $driver, string $kind, string $operandSql): array
    {
        [, $textValue] = $this->jsonExpressions($driver);

        if ($kind === 'text') {
            return [$this->exactTextSql($driver, $textValue), $this->exactTextSql($driver, $operandSql)];
        }

        return match ($driver) {
            'sqlite' => [$textValue, "json_extract({$operandSql}, '$')"],
            'pgsql' => ['role_values.value', "CAST({$operandSql} AS jsonb)"],
            'mariadb' => $kind === 'boolean'
                ? [$textValue, $operandSql]
                : [
                    "CAST(CASE WHEN {$textValue} REGEXP '^-?[0-9]{1,35}([.][0-9]{1,30})?$' THEN {$textValue} END AS DECIMAL(65,30))",
                    "CAST({$operandSql} AS DECIMAL(65,30))",
                ],
            default => ['role_values.value', "JSON_EXTRACT({$operandSql}, '$')"],
        };
    }

    /**
     * @param  literal-string  $expression
     * @return literal-string
     */
    public function exactTextSql(string $driver, string $expression): string
    {
        return match ($driver) {
            'sqlite' => "CAST({$expression} AS BLOB)",
            'pgsql' => "(CAST({$expression} AS text) COLLATE \"C\")",
            default => "CAST({$expression} AS BINARY)",
        };
    }
}
