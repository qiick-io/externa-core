<?php

declare(strict_types=1);

namespace App\Services\Collections;

use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Services\Api\CollectionPermissionEnforcerService;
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
    ) {}

    /**
     * @return LengthAwarePaginator<int, array{id: int, label: string}>
     */
    public function paginateForField(
        CollectionField $field,
        Request $readableBy,
        ?string $search = null,
        int $perPage = 20,
        ?int $relatedCollectionIdOverride = null,
        ?string $displayFieldOverride = null,
    ): LengthAwarePaginator {
        $relatedCollectionId = $relatedCollectionIdOverride ?? (int) data_get($field->settings, 'related_collection_id');
        abort_unless($relatedCollectionId > 0 && $this->isRelationTarget($field->type, $field->settings ?? [], $relatedCollectionId), 404);

        $source = Collection::query()->findOrFail($field->collection_id);
        $permissions = app(CollectionPermissionEnforcerService::class);
        abort_unless($permissions->isCollectionReadable($readableBy, $source), 404);
        $sourceFields = $permissions->fieldGrantsForForm($readableBy, $source);
        abort_unless($sourceFields === null || ($sourceFields[$field->name]['read'] ?? false), 404);

        $relatedCollection = Collection::query()->find($relatedCollectionId);
        if ($relatedCollection === null) {
            return $this->emptyPaginator($perPage);
        }

        $displayField = $displayFieldOverride
            ?? (string) (data_get($field->settings, 'display_field') ?: 'id');
        if ($displayField === '') {
            $displayField = 'id';
        }
        $displayTemplate = data_get($field->settings, 'display_template');
        $filter = $this->normalizeRelationFilter(data_get($field->settings, 'filter'));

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

    /** @param array<string, mixed> $settings */
    private function isRelationTarget(FieldTypeEnum $type, array $settings, int $id): bool
    {
        if ($type === FieldTypeEnum::Blocks) {
            foreach (app(BlocksFieldSchemaService::class)->normalizeBlockTypes($settings['block_types'] ?? null) as $block) {
                foreach ($block['fields'] as $nested) {
                    $nestedType = FieldTypeEnum::tryFrom($nested['type']);
                    if ($nestedType !== null && $this->isRelationTarget($nestedType, $nested['settings'], $id)) {
                        return true;
                    }
                }
            }

            return false;
        }
        if ($type === FieldTypeEnum::M2a) {
            $allowed = $settings['allowed_collection_ids'] ?? [];

            return is_array($allowed) && ($allowed === [] || in_array($id, array_map(intval(...), $allowed), true));
        }

        return $type->isRelationType() && (int) ($settings['related_collection_id'] ?? 0) === $id;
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
        $query = CollectionItem::query()
            ->where('collection_id', $relatedCollection->id)
            ->latest('id');

        $visible = null;
        if ($readableBy !== null) {
            $permissions = app(CollectionPermissionEnforcerService::class);
            abort_unless($permissions->isCollectionReadable($readableBy, $relatedCollection), 404);
            $grants = $permissions->fieldGrantsForForm($readableBy, $relatedCollection);
            if ($grants !== null) {
                $visible = array_filter($grants, static fn (array $flags): bool => $flags['read']);
                if (array_diff_key($filter, $visible) !== []) {
                    return $this->emptyPaginator($perPage);
                }
            }
            $permissions->constrainReadableItems($readableBy, $relatedCollection, $query);
        }
        $this->applyRelationFilter($query, $relatedCollection, $filter);

        if ($search !== null && $search !== '') {
            $pattern = '%'.mb_strtolower($search).'%';
            $fieldIds = $visible === null ? null : $relatedCollection->fields()->whereIn('name', array_keys($visible))->pluck('id');
            $query->whereHas('fieldValues', function ($sub) use ($pattern, $fieldIds): void {
                if ($fieldIds !== null) {
                    $sub->whereIn('field_id', $fieldIds);
                }
                // raw-sql: reviewed — filter/search; values bound; SQL fragments from driver helpers only
                $sub->whereRaw($this->valueLikeSql().' LIKE ?', [$pattern]);
            });
        }

        /** @var \Illuminate\Pagination\LengthAwarePaginator<int, CollectionItem> $paginator */
        $paginator = $query->paginate($perPage);

        return $paginator->through(function (CollectionItem $item) use ($displayField, $displayTemplate, $visible): array {
            return [
                'id' => $item->id,
                'label' => $this->resolveLabel($item, $displayField, $displayTemplate, $visible),
            ];
        });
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
     *
     * @param  array<string, mixed>|null  $visible
     */
    public function resolveLabel(CollectionItem $item, string $displayField, ?string $displayTemplate, ?array $visible = null): string
    {
        $data = $this->itemDataAccessor->flattenForLocale(
            $item,
            app(CollectionLocaleResolverService::class)->resolve(),
            false,
        );

        if ($visible !== null) {
            $data = array_intersect_key($data, $visible);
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
