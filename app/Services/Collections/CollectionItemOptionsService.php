<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\User;
use App\Services\Api\CollectionPermissionEnforcerService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Paginated id/label options for relation fields and admin selects.
 */
class CollectionItemOptionsService
{
    public function __construct(
        private CollectionItemDataAccessorService $itemDataAccessor,
        private CollectionPermissionEnforcerService $permissions,
        private BlocksFieldSchemaService $blocks,
    ) {}

    /**
     * @return LengthAwarePaginator<int, array{id: int, label: string}>
     */
    public function paginateForField(
        Request $readableBy,
        CollectionField $field,
        ?string $search = null,
        int $perPage = 20,
        ?int $relatedCollectionIdOverride = null,
        ?string $displayFieldOverride = null,
    ): LengthAwarePaginator {
        $source = $field->collection;
        abort_unless($source instanceof Collection && $this->isPickerCollectionReadable($readableBy, $source), 403);
        abort_unless($this->permissions->stripData($readableBy, $source, [$field->name => true]) !== [], 403);

        $relation = $this->relationDefinition($field, $relatedCollectionIdOverride);
        abort_if($relation === null, 404);

        $relatedCollectionId = $relatedCollectionIdOverride ?? (int) data_get($relation->settings, 'related_collection_id');

        $relatedCollection = Collection::query()->find($relatedCollectionId);
        if ($relatedCollection === null) {
            return $this->emptyPaginator($perPage);
        }

        abort_unless($this->isPickerCollectionReadable($readableBy, $relatedCollection), 403);
        abort_if(
            $displayFieldOverride !== null && $displayFieldOverride !== 'id'
            && $this->permissions->stripData($readableBy, $relatedCollection, [$displayFieldOverride => true]) === [],
            403,
        );

        $displayField = $displayFieldOverride
            ?? (string) (data_get($relation->settings, 'display_field') ?: 'id');
        if ($displayField === '') {
            $displayField = 'id';
        }
        $displayTemplate = data_get($relation->settings, 'display_template');
        $filter = $this->normalizeRelationFilter(data_get($relation->settings, 'filter'));

        return $this->paginateForCollection(
            $relatedCollection,
            $displayField,
            is_string($displayTemplate) ? $displayTemplate : null,
            $filter,
            $search,
            $perPage,
            $readableBy,
        );
    }

    private function isPickerCollectionReadable(Request $request, Collection $collection): bool
    {
        $user = $request->user();

        return $user instanceof User
            && app(OrganisationScopeService::class)->canAccess($user, $collection->organisation_id)
            && $this->permissions->isCollectionReadable($request, $collection);
    }

    /**
     * Nested block editors share the parent field ID. Match their saved schema before using
     * an override so the editor can select only targets it actually defines.
     */
    private function relationDefinition(CollectionField $field, ?int $target): ?CollectionField
    {
        if ($field->type->isRelationType()) {
            return $target === null || (int) data_get($field->settings, 'related_collection_id') === $target ? $field : null;
        }

        if ($field->type === FieldTypeEnum::M2a) {
            $allowed = data_get($field->settings, 'allowed_collection_ids', []);

            return $target !== null && is_array($allowed) && in_array($target, array_map(intval(...), $allowed), true) ? $field : null;
        }

        if ($field->type === FieldTypeEnum::Blocks && $target !== null) {
            foreach ($this->blocks->blockTypeMap($field) as $block) {
                foreach ($block['fields'] as $definition) {
                    $relation = $this->relationDefinition($this->blocks->toFieldDefinition($definition), $target);

                    if ($relation !== null) {
                        return $relation;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, scalar|null>  $filter
     * @return LengthAwarePaginator<int, array{id: int, label: string}>
     */
    public function paginateForCollection(
        Collection $relatedCollection,
        string $displayField = 'title',
        ?string $displayTemplate = null,
        array $filter = [],
        ?string $search = null,
        int $perPage = 20,
        ?Request $readableBy = null,
    ): LengthAwarePaginator {
        $paginator = $this->optionQuery($relatedCollection, $filter, $search, $readableBy)->paginate($perPage);

        return $paginator->through(fn (CollectionItem $item): array => [
            'id' => $item->id,
            'label' => $this->resolveLabel($item, $displayField, $displayTemplate, $readableBy, $relatedCollection),
        ]);
    }

    /**
     * Prepare the same permission-scoped search for single-collection and combined pickers.
     *
     * @param  array<string, scalar|null>  $filter
     * @return Builder<CollectionItem>
     */
    public function optionQuery(
        Collection $relatedCollection,
        array $filter,
        ?string $search,
        ?Request $readableBy,
    ): Builder {
        // The label needs the item's values; without eager loading each row runs three queries.
        $query = CollectionItem::query()
            ->with(['collection.fields', 'fieldValues'])
            ->where('collection_id', $relatedCollection->id)
            ->latest('id');

        if ($readableBy !== null) {
            $this->permissions->constrainReadableItems($readableBy, $relatedCollection, $query);
            abort_if(count($this->permissions->stripData($readableBy, $relatedCollection, $filter)) !== count($filter), 403);
        }

        $this->applyRelationFilter($query, $relatedCollection, $filter);

        if ($search !== null && $search !== '') {
            $pattern = '%'.mb_strtolower($search).'%';
            $readableFieldIds = null;
            if ($readableBy !== null) {
                $fieldsByName = $relatedCollection->fields()->pluck('id', 'name')->all();
                $readableFieldIds = array_values($this->permissions->stripData($readableBy, $relatedCollection, $fieldsByName));
            }

            $query->whereHas('fieldValues', function ($sub) use ($pattern, $readableFieldIds): void {
                if ($readableFieldIds !== null) {
                    $sub->whereIn('field_id', $readableFieldIds);
                }

                // raw-sql: reviewed — filter/search; values bound; SQL fragments from driver helpers only
                $sub->whereRaw($this->valueLikeSql().' LIKE ?', [$pattern]);
            });
        }

        return $query;
    }

    /**
     * @param  array<string, scalar|null>  $filter
     * @param  Builder<CollectionItem>  $query
     */
    private function applyRelationFilter(Builder $query, Collection $relatedCollection, array $filter): void
    {
        if ($filter === []) {
            return;
        }

        $relatedCollection->loadMissing('fields');
        $fieldsByName = $relatedCollection->fields->keyBy('name');

        foreach ($filter as $fieldName => $expectedValue) {
            if (! is_string($fieldName) || $expectedValue === null || $expectedValue === '') {
                continue;
            }

            $field = $fieldsByName->get($fieldName);
            if (! $field instanceof CollectionField) {
                continue;
            }

            $query->whereHas('fieldValues', function ($sub) use ($field, $expectedValue): void {
                $sub->where('field_id', $field->id)
                    ->whereNull('locale')
                    ->where('position', 0)
                    // raw-sql: reviewed — filter/search; values bound; SQL fragments from driver helpers only
                    ->whereRaw($this->jsonScalarEqualsSql().' = ?', [(string) $expectedValue]);
            });
        }
    }

    /**
     * Resolve a human-readable label for a related collection item.
     */
    public function resolveLabel(CollectionItem $item, string $displayField, ?string $displayTemplate, ?Request $readableBy = null, ?Collection $collection = null): string
    {
        $data = $this->itemDataAccessor->flattenForLocale(
            $item,
            app(CollectionLocaleResolverService::class)->resolve(),
            false,
        );

        if ($readableBy !== null && $collection !== null) {
            $data = $this->permissions->stripData($readableBy, $collection, $data);
        }

        if (is_string($displayTemplate) && trim($displayTemplate) !== '') {
            $label = preg_replace_callback(
                '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
                static function (array $matches) use ($data): string {
                    $fieldName = $matches[1];
                    $value = $data[$fieldName] ?? null;

                    if (is_scalar($value) && $value !== '') {
                        return (string) $value;
                    }

                    return '';
                },
                $displayTemplate,
            );

            $label = trim(preg_replace('/\s+/', ' ', (string) $label) ?? '');

            if ($label !== '') {
                return $label;
            }
        }

        if ($displayField === 'id') {
            return '#'.$item->id;
        }

        $value = $data[$displayField] ?? null;

        if (is_scalar($value) && $value !== '') {
            return (string) $value;
        }

        return '#'.$item->id;
    }

    /**
     * @return array<string, scalar|null>
     */
    private function normalizeRelationFilter(mixed $filter): array
    {
        if (! is_array($filter)) {
            return [];
        }

        $out = [];
        foreach ($filter as $fieldName => $expectedValue) {
            if (! is_string($fieldName) || ! is_scalar($expectedValue)) {
                continue;
            }

            $out[$fieldName] = $expectedValue;
        }

        return $out;
    }

    private function valueLikeSql(): string
    {
        return match (DB::getDriverName()) {
            'pgsql' => 'LOWER(value::text)',
            'sqlite' => "LOWER(CAST(json_extract(value, '$') AS TEXT))",
            'mysql', 'mariadb' => 'LOWER(JSON_UNQUOTE(value))',
            default => 'LOWER(CAST(value AS TEXT))',
        };
    }

    private function jsonScalarEqualsSql(): string
    {
        return match (DB::getDriverName()) {
            'pgsql' => "value #>> '{}'",
            'sqlite' => "json_extract(value, '$')",
            'mysql', 'mariadb' => 'JSON_UNQUOTE(value)',
            default => 'JSON_UNQUOTE(value)',
        };
    }

    /**
     * @return LengthAwarePaginator<int, array{id: int, label: string}>
     */
    private function emptyPaginator(int $perPage): LengthAwarePaginator
    {
        return CollectionItem::query()
            // raw-sql: reviewed — filter/search; values bound; SQL fragments from driver helpers only
            ->whereRaw('1 = 0')
            ->paginate($perPage)
            ->through(fn (CollectionItem $item): array => [
                'id' => $item->id,
                'label' => '#'.$item->id,
            ]);
    }

    /**
     * The collections the actor may read.
     *
     * @return list<array{id: int, name: string, slug: string}>
     */
    public function collectionsForSelect(Request $readableBy): array
    {
        $permissions = app(CollectionPermissionEnforcerService::class);

        // Bounded: the collection catalog stays complete by design. Creation stops at
        // CollectionSchemaLimitService::COLLECTIONS_PER_INSTALLATION collections.
        return Collection::query()
            ->active()
            ->ordered()
            ->get(['id', 'name', 'slug'])
            ->filter(fn (Collection $collection): bool => $permissions->isCollectionReadable($readableBy, $collection))
            ->values()
            ->map(fn (Collection $collection): array => [
                'id' => $collection->id,
                'name' => $collection->name,
                'slug' => $collection->slug,
            ])
            ->all();
    }
}
