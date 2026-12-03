<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionItemValue;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Api\CollectionPermissionRulesService;
use App\Services\Api\PublicItemSortParserService;
use App\Services\Validation\FilterQueryLimitsService;
use App\Services\Validation\StringLimitsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Applies field-based filters and sort to collection item listing queries.
 *
 * Filter dialect (query string or GraphQL JSON):
 * - `filter[title]=foo` → contains (LIKE) — backward compatible
 * - `filter[title][_eq]=foo`, `_neq`, `_contains`, `_null=1`, `_nnull=1`
 * - `filter[count][_gte]=1`, `_lte`, `_gt`, `_lt`
 * - `filter[status][_in]=a,b,c` or array
 * - System columns: `filter[published_at][_gte]=2026-01-01`, `filter[id][_in]=1,2`
 *   ({@see self::SYSTEM_FILTER_COLUMNS}); system keys win over a same-named
 *   collection field; unsupported operators / invalid values → 422
 * - Depth-1 relational: `filter[author.name][_eq]=Ada` (hard cap
 *   {@see StringLimitsService::FILTER_MAX_RELATION_DEPTH}); deeper paths → 422
 *
 * When a {@see Request} is provided (Public REST/GraphQL), relational filters
 * require the related collection to be readable via
 * {@see CollectionPermissionEnforcerService} (same gate as `?include=`). An
 * unreadable related collection yields no matches (no value leak).
 */
class CollectionItemQueryService
{
    /** @var list<string> */
    public const SYSTEM_SORT_COLUMNS = ['id', 'created_at', 'updated_at', 'board_sort'];

    /**
     * Public/API filterable system columns on `collections_items`
     * (same allowlist as {@see PublicItemSortParserService::SYSTEM_COLUMNS}).
     *
     * @var list<string>
     */
    public const SYSTEM_FILTER_COLUMNS = ['id', 'created_at', 'updated_at', 'published_at'];

    /** @var list<string> */
    public const ID_FILTER_OPERATORS = [
        '_eq', '_neq', '_in', '_gt', '_gte', '_lt', '_lte',
    ];

    /** @var list<string> */
    public const DATETIME_FILTER_OPERATORS = [
        '_eq', '_gt', '_gte', '_lt', '_lte', '_null', '_nnull',
    ];

    /** @var list<string> */
    public const OPERATORS = [
        '_eq', '_neq', '_contains', '_in', '_null', '_nnull',
        '_gt', '_gte', '_lt', '_lte',
    ];

    public function __construct(
        private CollectionLocaleResolverService $localeResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @param  Builder<CollectionItem>  $query
     * @return Builder<CollectionItem>
     */
    public function applyFilters(
        Builder $query,
        Collection $collection,
        array $filters,
        ?string $locale = null,
        ?Request $request = null,
    ): Builder {
        $filters = FilterQueryLimitsService::assertValid($filters);

        $collection->loadMissing('fields');
        $fieldsByName = $collection->fields->keyBy('name');
        $locale ??= $this->localeResolver->resolve();
        $fieldRules = $request !== null
            ? app(CollectionPermissionEnforcerService::class)->resolveRules($request, $collection)
            : null;

        foreach ($filters as $fieldName => $value) {
            if (! is_string($fieldName) || $fieldName === '') {
                continue;
            }

            // A field the caller may not read (or a relation path through one) must not become a match oracle.
            $rootFieldName = explode('.', $fieldName, 2)[0];
            $isSystemColumn = $rootFieldName === $fieldName && in_array($fieldName, self::SYSTEM_FILTER_COLUMNS, true);
            if (
                $fieldRules !== null
                && ! $isSystemColumn
                && $fieldsByName->has($rootFieldName)
                && ! app(CollectionPermissionRulesService::class)->isFieldAllowed($fieldRules, $rootFieldName, 'read')
            ) {
                // raw-sql: reviewed — deny-match on an unreadable field (no leak)
                $query->whereRaw('1 = 0');

                continue;
            }

            if (str_contains($fieldName, '.')) {
                $this->applyRelationalPathFilter(
                    $query,
                    $collection,
                    $fieldName,
                    $value,
                    $locale,
                    $request,
                );

                continue;
            }

            // System columns win over a collection field with the same name.
            if (in_array($fieldName, self::SYSTEM_FILTER_COLUMNS, true)) {
                $this->applySystemFieldFilter($query, $fieldName, $value);

                continue;
            }

            $field = $fieldsByName->get($fieldName);
            if (! $field instanceof CollectionField) {
                continue;
            }

            $ops = $this->normalizeFieldFilter($value);
            if ($ops === []) {
                continue;
            }

            foreach ($ops as $operator => $operand) {
                $this->applyOperator($query, $field, $operator, $operand, $locale);
            }
        }

        return $query;
    }

    /**
     * Apply a system-column filter (`id` / timestamps) on `collections_items`.
     *
     * @param  Builder<CollectionItem>  $query
     *
     * @throws ValidationException
     */
    private function applySystemFieldFilter(Builder $query, string $column, mixed $value): void
    {
        $ops = $this->normalizeFieldFilter($value);
        if ($ops === []) {
            return;
        }

        $allowed = $column === 'id'
            ? self::ID_FILTER_OPERATORS
            : self::DATETIME_FILTER_OPERATORS;

        foreach ($ops as $operator => $operand) {
            if (! in_array($operator, $allowed, true)) {
                throw ValidationException::withMessages([
                    "filter.{$column}" => "Operator [{$operator}] is not supported for system field [{$column}].",
                ]);
            }

            if ($column === 'id') {
                $this->applySystemIdOperator($query, $operator, $operand);

                continue;
            }

            $this->applySystemDateTimeOperator($query, $column, $operator, $operand);
        }
    }

    /**
     * @param  Builder<CollectionItem>  $query
     *
     * @throws ValidationException
     */
    private function applySystemIdOperator(Builder $query, string $operator, mixed $operand): void
    {
        if ($operator === '_in') {
            $ids = $this->parseSystemIdList($operand, 'filter.id._in');
            if ($ids === []) {
                $query->whereRaw('1 = 0');

                return;
            }

            $query->whereIn('id', $ids);

            return;
        }

        $id = $this->parseSystemIdScalar($operand, "filter.id.{$operator}");

        match ($operator) {
            '_eq' => $query->where('id', '=', $id),
            '_neq' => $query->where('id', '<>', $id),
            '_gt' => $query->where('id', '>', $id),
            '_gte' => $query->where('id', '>=', $id),
            '_lt' => $query->where('id', '<', $id),
            '_lte' => $query->where('id', '<=', $id),
            default => throw ValidationException::withMessages([
                'filter.id' => "Operator [{$operator}] is not supported for system field [id].",
            ]),
        };
    }

    /**
     * @param  Builder<CollectionItem>  $query
     *
     * @throws ValidationException
     */
    private function applySystemDateTimeOperator(
        Builder $query,
        string $column,
        string $operator,
        mixed $operand,
    ): void {
        if ($operator === '_null') {
            if ($this->isTruthyFilterFlag($operand)) {
                $query->whereNull($column);
            }

            return;
        }

        if ($operator === '_nnull') {
            if ($this->isTruthyFilterFlag($operand)) {
                $query->whereNotNull($column);
            }

            return;
        }

        $instant = $this->parseSystemDateTime($operand, "filter.{$column}.{$operator}");

        match ($operator) {
            '_eq' => $query->where($column, '=', $instant),
            '_gt' => $query->where($column, '>', $instant),
            '_gte' => $query->where($column, '>=', $instant),
            '_lt' => $query->where($column, '<', $instant),
            '_lte' => $query->where($column, '<=', $instant),
            default => throw ValidationException::withMessages([
                "filter.{$column}" => "Operator [{$operator}] is not supported for system field [{$column}].",
            ]),
        };
    }

    /**
     * Parse ISO-8601 datetime (date-only = start of that day, UTC).
     *
     * @throws ValidationException
     */
    private function parseSystemDateTime(mixed $operand, string $attribute): Carbon
    {
        if (! is_string($operand) && ! is_numeric($operand)) {
            throw ValidationException::withMessages([
                $attribute => 'System datetime filter values must be ISO 8601 strings.',
            ]);
        }

        $raw = trim((string) $operand);
        if ($raw === '') {
            throw ValidationException::withMessages([
                $attribute => 'System datetime filter values must be ISO 8601 strings.',
            ]);
        }

        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) === 1) {
                $parsed = Carbon::createFromFormat('Y-m-d', $raw, 'UTC');
                if ($parsed === null || $parsed->format('Y-m-d') !== $raw) {
                    throw new \InvalidArgumentException('Invalid date.');
                }

                return $parsed->startOfDay();
            }

            return Carbon::parse($raw, 'UTC')->utc();
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                $attribute => 'System datetime filter values must be valid ISO 8601 timestamps.',
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function parseSystemIdScalar(mixed $operand, string $attribute): int
    {
        if (is_bool($operand) || is_array($operand) || $operand === null || $operand === '') {
            throw ValidationException::withMessages([
                $attribute => 'System id filter values must be integers.',
            ]);
        }

        if (is_int($operand)) {
            return $operand;
        }

        if (is_string($operand) && preg_match('/^-?\d+$/', trim($operand)) === 1) {
            return (int) trim($operand);
        }

        if (is_float($operand) && floor($operand) === $operand) {
            return (int) $operand;
        }

        throw ValidationException::withMessages([
            $attribute => 'System id filter values must be integers.',
        ]);
    }

    /**
     * @return list<int>
     *
     * @throws ValidationException
     */
    private function parseSystemIdList(mixed $operand, string $attribute): array
    {
        if (is_array($operand)) {
            $parts = array_values($operand);
        } elseif (is_string($operand) || is_numeric($operand)) {
            $parts = array_values(array_filter(
                array_map('trim', explode(',', (string) $operand)),
                fn (string $part): bool => $part !== '',
            ));
        } else {
            throw ValidationException::withMessages([
                $attribute => 'System id _in values must be a comma-separated list or array of integers.',
            ]);
        }

        $ids = [];
        foreach ($parts as $index => $part) {
            $ids[] = $this->parseSystemIdScalar($part, $attribute.'.'.$index);
        }

        return $ids;
    }

    private function isTruthyFilterFlag(mixed $operand): bool
    {
        return filter_var($operand, FILTER_VALIDATE_BOOLEAN)
            || $operand === '1'
            || $operand === 1
            || $operand === true;
    }

    /**
     * Apply a depth-1 dotted filter (`relation.relatedField`) via EXISTS/IN subqueries.
     *
     * @param  Builder<CollectionItem>  $query
     */
    private function applyRelationalPathFilter(
        Builder $query,
        Collection $collection,
        string $path,
        mixed $value,
        string $locale,
        ?Request $request,
    ): void {
        $parts = explode('.', $path);
        if (count($parts) !== StringLimitsService::FILTER_MAX_RELATION_DEPTH + 1) {
            return;
        }

        [$relationName, $relatedFieldName] = $parts;

        $collection->loadMissing('fields');
        $relationField = $collection->fields->firstWhere('name', $relationName);
        if (! $relationField instanceof CollectionField) {
            return;
        }

        $relationType = $relationField->type;
        if (! $relationType->isRelationType()) {
            return;
        }

        $relatedCollectionId = (int) data_get($relationField->settings, 'related_collection_id');
        if ($relatedCollectionId <= 0) {
            return;
        }

        $relatedCollection = Collection::query()
            ->with(['fields' => fn ($q) => $q->ordered()])
            ->find($relatedCollectionId);

        if (! $relatedCollection instanceof Collection) {
            return;
        }

        $relatedField = $relatedCollection->fields->firstWhere('name', $relatedFieldName);
        if (! $relatedField instanceof CollectionField) {
            return;
        }

        $ops = $this->normalizeFieldFilter($value);
        if ($ops === []) {
            return;
        }

        if ($request !== null) {
            $enforcer = app(CollectionPermissionEnforcerService::class);
            if (! $enforcer->isCollectionReadable($request, $relatedCollection)) {
                // raw-sql: reviewed — deny-match when related collection is not readable (no leak)
                $query->whereRaw('1 = 0');

                return;
            }
        }

        $relatedIdsQuery = CollectionItem::query()
            ->where('collection_id', $relatedCollection->id)
            ->select('collections_items.id');

        // Scalar filter on the related collection only; the Request checks the related field's read grant (a scalar never nests further).
        $this->applyFilters($relatedIdsQuery, $relatedCollection, [$relatedFieldName => $value], $locale, $request);

        if ($request !== null) {
            app(CollectionPermissionEnforcerService::class)
                ->applyItemFilterToQuery($request, $relatedCollection, $relatedIdsQuery);
        }

        if ($relationType->isMultipleRelationType()) {
            $this->applyMultipleRelationIdMatch($query, $relationField, $relatedIdsQuery);

            return;
        }

        $this->applyManyToOneRelationIdMatch($query, $relationField, $relatedIdsQuery);
    }

    /**
     * Match parent M2O field values whose JSON scalar id is in the related-ids subquery.
     *
     * The stored id is compared numerically so PostgreSQL does not reject `text = bigint`.
     *
     * @param  Builder<CollectionItem>  $query
     * @param  Builder<CollectionItem>  $relatedIdsQuery
     */
    private function applyManyToOneRelationIdMatch(
        Builder $query,
        CollectionField $relationField,
        Builder $relatedIdsQuery,
    ): void {
        $query->whereHas('fieldValues', function (Builder $fv) use ($relationField, $relatedIdsQuery): void {
            $fv->where('field_id', $relationField->id)
                ->where('position', 0)
                ->whereNull('locale');

            // raw-sql: reviewed — relational deep filter; subquery bindings rebound; SQL from driver helpers
            $fv->whereRaw(
                $this->valueNumericSql().' IN ('.$relatedIdsQuery->toSql().')',
                $relatedIdsQuery->getBindings(),
            );
        });
    }

    /**
     * Match parent M2M/O2M links whose `related_item_id` is in the related-ids subquery.
     *
     * Array storage writes one `{"related_item_id": N, "meta": {...}}` row per position,
     * so every position is checked and the id is compared as an integer (1 never matches 12 or 100).
     *
     * @param  Builder<CollectionItem>  $query
     * @param  Builder<CollectionItem>  $relatedIdsQuery
     */
    private function applyMultipleRelationIdMatch(
        Builder $query,
        CollectionField $relationField,
        Builder $relatedIdsQuery,
    ): void {
        $query->whereHas('fieldValues', function (Builder $fv) use ($relationField, $relatedIdsQuery): void {
            $fv->where('field_id', $relationField->id)
                ->whereNull('locale');

            // raw-sql: reviewed — M2M deep filter; subquery bindings rebound; SQL from driver helper
            $fv->whereRaw(
                $this->valueRelatedItemIdSql().' IN ('.$relatedIdsQuery->toSql().')',
                $relatedIdsQuery->getBindings(),
            );
        });
    }

    /**
     * Integer `related_item_id` of a junction-object value; NULL when the value is not such an object.
     *
     * ponytail: legacy bare-int link rows (pre junction objects) yield NULL and never match;
     * the normalizer rewrites them on save, so add a scalar fallback only if such rows reappear.
     */
    private function valueRelatedItemIdSql(): string
    {
        return match (DB::getDriverName()) {
            'pgsql' => "(value ->> 'related_item_id')::bigint",
            'mysql', 'mariadb' => "CAST(JSON_VALUE(value, '$.related_item_id') AS UNSIGNED)",
            default => "json_extract(value, '$.related_item_id')",
        };
    }

    /**
     * Push role conditions down before counts, pagination, search limits or export.
     * SQL fragments use fixed driver expressions and bind operands, locales and draft values.
     *
     * @param  Builder<CollectionItem>  $query
     * @param  array<string, mixed>|null  $itemFilter
     * @return Builder<CollectionItem>
     */
    public function applyPermissionItemFilter(Builder $query, Collection $collection, ?array $itemFilter, ?string $locale = null): Builder
    {
        if ($itemFilter === null) {
            return $query;
        }

        $locale ??= $this->localeResolver->resolve();
        $driver = DB::connection($query->getModel()->getConnectionName())->getDriverName();
        $items = $query->getQuery();
        $valuesTable = (new CollectionItemValue)->getTable();
        $itemKey = $query->getModel()->getQualifiedKeyName();

        $this->applyPermissionGroups($items, $collection, $itemFilter, $locale, $driver, fn (CollectionField $field): QueryBuilder => $items
            ->newQuery()
            ->from($valuesTable, 'role_values')
            ->whereColumn('role_values.item_id', $itemKey)
            ->where('role_values.field_id', $field->id));

        return $query;
    }

    /**
     * Replays v1.5.5 filter handling for the read-only upgrade report.
     *
     * @param  Builder<CollectionItem>  $query
     * @param  array<string, mixed>|null  $itemFilter
     * @return Builder<CollectionItem>
     */
    public function applyLegacyPermissionItemFilter(Builder $query, Collection $collection, ?array $itemFilter, string $locale): Builder
    {
        $filterGroups = [];

        foreach (CollectionPermissionRulesService::itemFilterRuleGroups($itemFilter) as $rules) {
            $filters = [];

            foreach ($rules as $rule) {
                $filters = array_replace($filters, $this->legacyPermissionRuleToDialect($rule));
            }

            if ($filters === []) {
                return $query;
            }

            $filterGroups[] = $filters;
        }

        if ($filterGroups === []) {
            return $query;
        }

        return $query->where(function (Builder $alternatives) use ($filterGroups, $collection, $locale): void {
            foreach ($filterGroups as $filters) {
                $alternatives->orWhere(fn (Builder $conditions) => $this->applyFilters($conditions, $collection, $filters, $locale));
            }
        });
    }

    /**
     * Translate a v1.5.5 role condition for the upgrade report.
     *
     * @return array<string, mixed>
     */
    private function legacyPermissionRuleToDialect(mixed $rule): array
    {
        if (! is_array($rule)) {
            return [];
        }

        $fieldName = $rule['field'] ?? null;
        $operator = (string) ($rule['operator'] ?? 'equals');
        $listingOperator = match ($operator) {
            'equals' => '_eq',
            'not_equals' => '_neq',
            'empty' => '_null',
            'not_empty' => '_nnull',
            default => null,
        };

        if (! is_string($fieldName) || $fieldName === '' || $listingOperator === null) {
            return [];
        }

        $operand = in_array($listingOperator, ['_null', '_nnull'], true) ? true : ($rule['value'] ?? null);

        return [$fieldName => [$listingOperator => $operand]];
    }

    /**
     * Draft inputs are normalized exactly like a saved item before being evaluated.
     *
     * @param  array<string, mixed>|null  $itemFilter
     * @param  array<string, mixed>  $normalizedDraft
     */
    public function isMatchingPermissionDraft(Collection $collection, ?array $itemFilter, array $normalizedDraft, string $locale): bool
    {
        if ($itemFilter === null) {
            return true;
        }

        $connection = DB::connection($collection->getConnectionName());
        $driver = $connection->getDriverName();
        $query = $connection->query()->selectRaw('1');
        $this->applyPermissionGroups($query, $collection, $itemFilter, $locale, $driver, fn (CollectionField $field): ?QueryBuilder => $this
            ->draftRows($query, $driver, $field, $normalizedDraft[$field->name] ?? null));

        return $query->exists();
    }

    /**
     * @param  array<string, mixed>|null  $itemFilter
     * @param  callable(CollectionField): ?QueryBuilder  $rowsForField
     */
    private function applyPermissionGroups(
        QueryBuilder $query,
        Collection $collection,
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

                $this->applyPermissionGroups($query, $collection, $candidate, $locale, $driver, $rowsForField);
            }

            return;
        }

        $groups = CollectionPermissionRulesService::itemFilterRuleGroups($itemFilter);
        if (in_array([], $groups, true)) {
            return;
        }

        if ($groups === [] || ! in_array($driver, ['sqlite', 'pgsql', 'mysql', 'mariadb'], true)) {
            $query->whereRaw('1 = 0');

            return;
        }

        $collection->loadMissing('fields');
        $fields = $collection->fields->keyBy('name');

        $query->where(function (QueryBuilder $alternatives) use ($groups, $fields, $locale, $driver, $rowsForField): void {
            foreach ($groups as $rules) {
                $alternatives->orWhere(function (QueryBuilder $conditions) use ($rules, $fields, $locale, $driver, $rowsForField): void {
                    foreach ($rules as $rule) {
                        $fieldName = is_array($rule) ? ($rule['field'] ?? null) : null;
                        $field = is_string($fieldName) ? $fields->get($fieldName) : null;

                        if (! is_array($rule) || ! $field instanceof CollectionField || $field->type->isNoData()) {
                            $conditions->whereRaw('1 = 0');

                            return;
                        }

                        $rows = $rowsForField($field);
                        if ($rows === null) {
                            $conditions->whereRaw('1 = 0');

                            return;
                        }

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
    private function applyPermissionCondition(QueryBuilder $query, QueryBuilder $rows, CollectionField $field, array $rule, string $locale, string $driver): void
    {
        $operator = $rule['operator'] ?? null;
        if ($operator === 'empty') {
            $query->whereNotExists($rows->selectRaw('1'));

            return;
        }

        $kind = $this->valueKind($field);
        $operand = $this->normalizeOperand($kind, $rule['value'] ?? null);
        if ($operator !== 'not_empty' && (! in_array($operator, ['equals', 'not_equals'], true) || $operand === null)) {
            $query->whereRaw('1 = 0');

            return;
        }

        // MariaDB stores JSON numbers as text. Deny values that its exact decimal range cannot represent.
        if ($driver === 'mariadb' && in_array($kind, ['number', 'id'], true) && $operand !== null
            && preg_match('/^-?[0-9]{1,35}(\.[0-9]{1,30})?$/D', json_encode($operand, JSON_THROW_ON_ERROR)) !== 1
        ) {
            $query->whereRaw('1 = 0');

            return;
        }

        $primary = (clone $rows)->selectRaw('1')->where('role_values.position', 0);
        if ($field->translatable) {
            $primary->whereRaw($this->exactTextSql($driver, 'role_values.locale').' = '.$this->exactTextSql($driver, '?'), [$locale]);
        } else {
            $primary->whereNull('role_values.locale');
        }

        [$valueType, $textValue] = $this->jsonExpressions($driver);
        $accepted = $this->typeCheckSql($driver, $kind, $valueType);
        $bindings = [];

        if ($kind === 'text') {
            // Whitespace-only stored text is ambiguous in legacy rules. Do not grant on it.
            $accepted .= " AND TRIM(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$textValue}, ?, ''), ?, ''), ?, ''), ?, ''), ?, '')) <> ''";
            $bindings = ["\t", "\n", "\r", "\v", "\f"];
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

        if ($operator !== 'not_empty') {
            $comparison = $operator === 'equals' ? '=' : '<>';
            [$actualSql, $expectedSql, $binding] = $this->comparisonSql($driver, $kind, $textValue, $operand);
            $accepted .= " AND {$actualSql} {$comparison} {$expectedSql}";
            $bindings[] = $binding;
        }

        $accepted .= $field->translatable ? ' AND role_values.locale IS NOT NULL' : ' AND role_values.locale IS NULL';
        if (! $field->hasArrayStorage()) {
            $accepted .= ' AND role_values.position = 0';
        }

        // SQL UNKNOWN (e.g. a malformed legacy value) must also reject the row.
        $contrary = $rows->selectRaw('1')->whereRaw("CASE WHEN {$accepted} THEN 0 ELSE 1 END = 1", $bindings);
        $query->whereExists($primary)->whereNotExists($contrary);
    }

    private function valueKind(CollectionField $field): string
    {
        return match ($field->type) {
            FieldTypeEnum::Boolean => 'boolean',
            FieldTypeEnum::Number, FieldTypeEnum::Slider => 'number',
            FieldTypeEnum::Image, FieldTypeEnum::Files, FieldTypeEnum::ManyToOne => 'id',
            FieldTypeEnum::Map, FieldTypeEnum::OneToMany, FieldTypeEnum::ManyToMany, FieldTypeEnum::M2a, FieldTypeEnum::Blocks => 'object',
            default => 'text',
        };
    }

    private function normalizeOperand(string $kind, mixed $operand): string|int|float|bool|null
    {
        if (is_string($operand) && str_contains($operand, "\0")) {
            return null;
        }

        return match ($kind) {
            'boolean' => match (is_string($operand) ? strtolower(trim($operand)) : $operand) {
                true, 1, 1.0, 'true', '1', 'on', 'yes' => true,
                false, 0, 0.0, 'false', '0', 'off', 'no' => false,
                default => null,
            },
            'number', 'id' => $this->normalizeNumber($kind, $operand),
            'text' => is_string($operand) && trim($operand, " \t\n\r\v\f") !== '' ? $operand : null,
            default => null,
        };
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

    /**
     * Compare bound values without implicit SQL coercion or collation.
     *
     * @param  literal-string  $textValue
     * @return array{literal-string, literal-string, string}
     */
    private function comparisonSql(string $driver, string $kind, string $textValue, mixed $operand): array
    {
        if ($kind === 'text') {
            return [$this->exactTextSql($driver, $textValue), $this->exactTextSql($driver, '?'), (string) $operand];
        }

        $json = json_encode($operand, JSON_THROW_ON_ERROR);

        return match ($driver) {
            'sqlite' => [$textValue, "json_extract(?, '$')", $json],
            'pgsql' => ['role_values.value', 'CAST(? AS jsonb)', $json],
            'mariadb' => $kind === 'boolean'
                ? [$textValue, '?', $json]
                : [
                    "CAST(CASE WHEN {$textValue} REGEXP '^-?[0-9]{1,35}([.][0-9]{1,30})?$' THEN {$textValue} END AS DECIMAL(65,30))",
                    'CAST(? AS DECIMAL(65,30))',
                    $json,
                ],
            default => ['role_values.value', "JSON_EXTRACT(?, '$')", $json],
        };
    }

    /**
     * @param  literal-string  $expression
     * @return literal-string
     */
    private function exactTextSql(string $driver, string $expression): string
    {
        return match ($driver) {
            'sqlite' => "CAST({$expression} AS BLOB)",
            'pgsql' => "(CAST({$expression} AS text) COLLATE \"C\")",
            default => "CAST({$expression} AS BINARY)",
        };
    }

    /**
     * Supply the same locale and position slots the value writer would persist, without inserting rows.
     */
    private function draftRows(QueryBuilder $query, string $driver, CollectionField $field, mixed $draftValue): ?QueryBuilder
    {
        if ($field->translatable && $draftValue !== null && ! is_array($draftValue)) {
            return null;
        }

        $valuesByLocale = $field->translatable ? ($draftValue ?? []) : ['' => $draftValue];
        $rows = [];

        foreach ($valuesByLocale as $locale => $value) {
            if ($value === null) {
                continue;
            }

            if ($field->hasArrayStorage() && (! is_array($value) || ! array_is_list($value))) {
                return null;
            }

            foreach ($field->hasArrayStorage() ? $value : [$value] as $position => $entry) {
                if ($entry !== null) {
                    $rows[] = ['locale' => $field->translatable ? $locale : null, 'position' => $position, 'value' => $entry];
                }
            }
        }

        $payload = json_encode($rows, JSON_THROW_ON_ERROR);
        $draftRows = match ($driver) {
            'sqlite' => $query->newQuery()->fromRaw('json_each(?)', [$payload])
                ->selectRaw("json_extract(value, '$.locale') AS locale, json_extract(value, '$.position') AS position, value -> '$.value' AS value"),
            'pgsql' => $query->newQuery()->fromRaw('jsonb_to_recordset(CAST(? AS jsonb)) AS cells(locale text, position integer, value jsonb)', [$payload]),
            default => $query->newQuery()->fromRaw(
                "JSON_TABLE(?, '$[*]' COLUMNS (locale VARCHAR(16) PATH '$.locale', position INT PATH '$.position', value JSON PATH '$.value')) AS cells",
                [$payload],
            ),
        };

        return $query->newQuery()->fromSub($draftRows, 'role_values');
    }

    /**
     * Normalize a single field filter value into operator => operand map.
     *
     * @return array<string, mixed>
     */
    public function normalizeFieldFilter(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (! is_array($value)) {
            return ['_contains' => (string) $value];
        }

        $ops = [];
        $hasOperator = false;
        foreach ($value as $key => $operand) {
            if (is_string($key) && in_array($key, self::OPERATORS, true)) {
                $ops[$key] = $operand;
                $hasOperator = true;
            }
        }

        if ($hasOperator) {
            return $ops;
        }

        // Treat bare arrays as _in
        return ['_in' => array_values($value)];
    }

    /**
     * @param  Builder<CollectionItem>  $query
     */
    private function applyOperator(
        Builder $query,
        CollectionField $field,
        string $operator,
        mixed $operand,
        string $locale,
    ): void {
        if ($operator === '_null') {
            if (filter_var($operand, FILTER_VALIDATE_BOOLEAN) || $operand === '1' || $operand === 1) {
                $query->whereDoesntHave('fieldValues', function (Builder $sub) use ($field): void {
                    $sub->where('field_id', $field->id);
                });
            }

            return;
        }

        if ($operator === '_nnull') {
            if (filter_var($operand, FILTER_VALIDATE_BOOLEAN) || $operand === '1' || $operand === 1) {
                $query->whereHas('fieldValues', function (Builder $sub) use ($field): void {
                    $sub->where('field_id', $field->id);
                });
            }

            return;
        }

        $callback = function (Builder $sub) use ($field, $operator, $operand, $locale): void {
            $sub->where('field_id', $field->id)->where('position', 0);

            if ($field->translatable) {
                $sub->where('locale', $locale);
            } else {
                $sub->whereNull('locale');
            }

            match ($operator) {
                // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                '_eq' => $sub->whereRaw($this->valueTextSql().' = ?', [(string) $operand]),
                // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                '_neq' => $sub->whereRaw($this->valueTextSql().' <> ?', [(string) $operand]),
                // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                '_contains' => $sub->whereRaw($this->valueLikeSql()." LIKE ? ESCAPE '!'", [$this->containsPattern($operand)]),
                '_in' => $this->applyIn($sub, $operand),
                // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                '_gt' => $sub->whereRaw($this->valueNumericSql().' > ?', [(float) $operand]),
                // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                '_gte' => $sub->whereRaw($this->valueNumericSql().' >= ?', [(float) $operand]),
                // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                '_lt' => $sub->whereRaw($this->valueNumericSql().' < ?', [(float) $operand]),
                // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                '_lte' => $sub->whereRaw($this->valueNumericSql().' <= ?', [(float) $operand]),
                // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                default => $sub->whereRaw($this->valueLikeSql()." LIKE ? ESCAPE '!'", [$this->containsPattern($operand)]),
            };
        };

        if ($operator === '_neq') {
            $query->where(function (Builder $q) use ($callback, $field): void {
                $q->whereDoesntHave('fieldValues', function (Builder $sub) use ($field): void {
                    $sub->where('field_id', $field->id);
                })->orWhereHas('fieldValues', $callback);
            });

            return;
        }

        $query->whereHas('fieldValues', $callback);
    }

    /**
     * @param  Builder<CollectionItemValue>  $sub
     */
    private function applyIn(Builder $sub, mixed $operand): void
    {
        $values = is_array($operand)
            ? array_map('strval', $operand)
            : array_values(array_filter(array_map('trim', explode(',', (string) $operand)), fn ($v) => $v !== ''));

        if ($values === []) {
            // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
            $sub->whereRaw('1 = 0');

            return;
        }

        $placeholders = implode(',', array_fill(0, count($values), '?'));
        // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
        $sub->whereRaw($this->valueTextSql().' IN ('.$placeholders.')', $values);
    }

    /**
     * Restrict items whose date/datetime field value falls in [from, to] (inclusive days).
     *
     * Uses text compare so ISO date / datetime-local prefixes sort correctly
     * (numeric cast would break "2026-10-11").
     *
     * @param  Builder<CollectionItem>  $query
     * @return Builder<CollectionItem>
     */
    public function applyDateFieldRange(
        Builder $query,
        CollectionField $field,
        string $fromDate,
        string $toDate,
        ?string $locale = null,
    ): Builder {
        $locale ??= $this->localeResolver->resolve();
        $from = substr($fromDate, 0, 10);
        $to = substr($toDate, 0, 10);

        // Exclusive upper bound: day after `to` so datetime values on that day stay in range.
        $exclusiveEnd = Carbon::createFromFormat('Y-m-d', $to)
            ?->startOfDay()
            ->addDay()
            ->format('Y-m-d');

        if ($exclusiveEnd === null) {
            return $query;
        }

        $textSql = $this->valueTextSql();

        $query->whereHas('fieldValues', function (Builder $sub) use ($field, $locale, $textSql, $from, $exclusiveEnd): void {
            $sub->where('field_id', $field->id)->where('position', 0);

            if ($field->translatable) {
                $sub->where('locale', $locale);
            } else {
                $sub->whereNull('locale');
            }

            // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
            $sub->whereRaw($textSql.' >= ?', [$from])
                // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                ->whereRaw($textSql.' < ?', [$exclusiveEnd]);
        });

        return $query;
    }

    /**
     * Apply listing sort. Supports system columns and simple scalar field names
     * (not nested `parent.child` paths). Defaults to latest id.
     *
     * @param  Builder<CollectionItem>  $query
     * @return array{sort: string, direction: string}
     */
    public function applySort(
        Builder $query,
        Collection $collection,
        ?string $sort,
        ?string $direction,
        ?string $locale = null,
    ): array {
        $direction = ($direction ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $sort = is_string($sort) ? trim($sort) : '';
        $locale ??= $this->localeResolver->resolve();

        if ($sort !== '' && in_array($sort, self::SYSTEM_SORT_COLUMNS, true)) {
            if ($sort === 'board_sort') {
                // Nulls last so untouched cards stay below manually ordered ones.
                // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                $query->orderByRaw('board_sort is null asc')
                    ->orderBy('board_sort', $direction)
                    ->orderByDesc('id');
            } else {
                $query->orderBy($sort, $direction);
            }

            return ['sort' => $sort, 'direction' => $direction];
        }

        if ($sort !== '' && ! str_contains($sort, '.')) {
            $collection->loadMissing('fields');
            $field = $collection->fields->firstWhere('name', $sort);
            if ($field instanceof CollectionField && $this->isSortableField($field)) {
                $valueSql = $this->valueOrderSql();
                $sub = CollectionItemValue::query()
                    // raw-sql: reviewed — item filters/sort; operands bound; SQL fragments from driver helpers only
                    ->selectRaw($valueSql)
                    ->whereColumn('collections_items_values.item_id', 'collections_items.id')
                    ->where('field_id', $field->id)
                    ->where('position', 0)
                    ->limit(1);

                if ($field->translatable) {
                    $sub->where('locale', $locale);
                } else {
                    $sub->whereNull('locale');
                }

                $query->orderBy($sub, $direction)->orderBy('id', 'desc');

                return ['sort' => $sort, 'direction' => $direction];
            }
        }

        $query->latest('id');

        return ['sort' => 'id', 'direction' => 'desc'];
    }

    /**
     * Public CMS API multi-key sort. Empty keys → latest(id). Always ends with id tiebreaker.
     * Nulls sort last in both directions.
     *
     * @param  Builder<CollectionItem>  $query
     * @param  list<array{name: string, direction: 'asc'|'desc', field: ?CollectionField}>  $keys
     */
    public function applyPublicSort(
        Builder $query,
        Collection $collection,
        array $keys,
        ?string $locale = null,
    ): void {
        if ($keys === []) {
            $query->latest('id');

            return;
        }

        $locale ??= $this->localeResolver->resolve();

        foreach ($keys as $key) {
            $direction = $key['direction'] === 'asc' ? 'asc' : 'desc';
            $field = $key['field'];

            if ($field instanceof CollectionField) {
                $valueSql = $this->publicValueOrderSql($field);
                $sub = CollectionItemValue::query()
                    // raw-sql: reviewed — public sort; field id/locale bound; SQL from driver helpers
                    ->selectRaw($valueSql)
                    ->whereColumn('collections_items_values.item_id', 'collections_items.id')
                    ->where('field_id', $field->id)
                    ->where('position', 0)
                    ->limit(1);

                if ($field->translatable) {
                    $sub->where('locale', $locale);
                } else {
                    $sub->whereNull('locale');
                }

                // Nulls last: missing translation / empty value after the keyed rows.
                // raw-sql: reviewed — subquery bindings rebound via orderBy
                $query->orderByRaw('('.$sub->toSql().') is null asc', $sub->getBindings())
                    ->orderBy($sub, $direction);

                continue;
            }

            $column = $key['name'];
            // raw-sql: reviewed — column from allowlist only (PublicItemSortParserService::SYSTEM_COLUMNS)
            $query->orderByRaw($column.' is null asc')
                ->orderBy($column, $direction);
        }

        $query->orderByDesc('id');
    }

    /**
     * Whether a collection field may be used as a Public API sort key.
     */
    public function isPubliclySortableField(CollectionField $field): bool
    {
        return $this->isSortableField($field);
    }

    private function isSortableField(CollectionField $field): bool
    {
        $type = $field->type;

        if ($type->isArrayStorage() || $type->isRelationType()) {
            return false;
        }

        return ! in_array($type, [
            FieldTypeEnum::Image,
            FieldTypeEnum::Files,
            FieldTypeEnum::Map,
            FieldTypeEnum::M2a,
            FieldTypeEnum::Wysiwyg,
            FieldTypeEnum::Markdown,
            FieldTypeEnum::Code,
        ], true);
    }

    private function publicValueOrderSql(CollectionField $field): string
    {
        $type = $field->type instanceof FieldTypeEnum
            ? $field->type
            : FieldTypeEnum::tryFrom((string) $field->type);

        if (in_array($type, [FieldTypeEnum::Number, FieldTypeEnum::Slider], true)) {
            return $this->valueNumericSql();
        }

        return $this->valueTextSql();
    }

    /**
     * `%operand%` with the operand's own `%`, `_` and `!` matched literally. `!` is the
     * ESCAPE character because, unlike a backslash, it needs no quoting on any driver.
     */
    private function containsPattern(mixed $operand): string
    {
        return '%'.strtr(mb_strtolower((string) $operand), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private function valueLikeSql(): string
    {
        return 'LOWER('.$this->valueTextSql().')';
    }

    private function valueTextSql(): string
    {
        // jsonb/json scalars cast to text with surrounding quotes — unwrap for comparisons
        return match (DB::getDriverName()) {
            'pgsql' => "(value #>> '{}')",
            'sqlite' => "json_extract(value, '$')",
            'mysql', 'mariadb' => 'JSON_UNQUOTE(value)',
            default => 'CAST(value AS TEXT)',
        };
    }

    private function valueNumericSql(): string
    {
        return match (DB::getDriverName()) {
            'pgsql' => "(NULLIF({$this->valueTextSql()}, ''))::numeric",
            'mysql', 'mariadb' => 'CAST('.$this->valueTextSql().' AS DECIMAL(65,10))',
            default => 'CAST('.$this->valueTextSql().' AS REAL)',
        };
    }

    private function valueOrderSql(): string
    {
        return $this->valueTextSql();
    }
}
