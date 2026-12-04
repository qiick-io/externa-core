<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\CollectionItemValue;
use App\Services\Api\CollectionPermissionEnforcerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Resources\PerimeterEvaluatorService;

/** Applies the collection, item and field lanes before the application reads protected values. */
final readonly class CollectionReadPerimeterService
{
    public function __construct(
        private PerimeterEvaluatorService $perimeter,
        private CollectionItemFilterCompilerService $itemFilters,
        private TeamContextContract $teams,
        private ResourceGrantRollbackService $rollback,
    ) {}

    public function isEnabled(): bool
    {
        return $this->rollback->requiresHttpIntersection();
    }

    public function allowsCollection(Collection $collection): bool
    {
        return $this->query($collection, ExternaResourceRegistryService::COLLECTIONS)
            ?->useWritePdo()->where('record_key', $collection->id)->exists() ?? false;
    }

    /** @param Builder<Collection> $collections */
    public function constrainCollections(Builder $collections): void
    {
        $organisationId = $this->teams->currentId();
        $allowed = ! is_string($organisationId) ? null : $this->perimeter->constraintFor(new PerimeterRequestData(
            ExternaResourceRegistryService::COLLECTIONS,
            'read',
            $organisationId,
            new ResourceScopeData('boundary'),
        ))->query();
        $collections->useWritePdo()->whereIn('collections.id', $allowed?->select('record_key') ?? []);
    }

    /** @param Builder<CollectionItem> $items */
    public function constrainItems(Builder $items, Collection $collection, ?string $locale = null): void
    {
        $allowed = $this->query($collection, ExternaResourceRegistryService::ITEMS, $locale);
        $items->useWritePdo()->whereIn($items->getModel()->getQualifiedKeyName(), $allowed?->select('record_key') ?? []);
    }

    /**
     * Limit matches to items whose field the reader can see. A hidden value cannot influence totals.
     *
     * @param  Builder<CollectionItem>  $items
     */
    public function constrainForField(Builder $items, Collection $collection, string $field, ?string $locale = null): void
    {
        $allowed = $this->query($collection, ExternaResourceRegistryService::FIELDS, $locale);
        $items->useWritePdo()->whereIn($items->getModel()->getQualifiedKeyName(), $allowed?->where('field_key', $field)->select('record_key') ?? []);
    }

    /** @param Builder<CollectionItemValue> $values */
    public function constrainFieldValues(Builder $values, Collection $collection, string $field, ?string $locale = null): void
    {
        $allowed = $this->query($collection, ExternaResourceRegistryService::FIELDS, $locale);
        $values->useWritePdo()->whereIn('collections_items_values.item_id', $allowed?->where('field_key', $field)->select('record_key') ?? []);
    }

    /**
     * Load one batch of permitted EAV rows. The caller has already scoped the items before pagination.
     *
     * @param  ModelCollection<int, CollectionItem>  $items
     */
    public function loadFields(ModelCollection $items, Collection $collection, ?string $locale = null): void
    {
        if ($items->isEmpty()) {
            return;
        }

        $allowed = $this->query($collection, ExternaResourceRegistryService::FIELDS, $locale);
        $valuesByItem = new ModelCollection;

        if ($allowed !== null) {
            $legacyFields = app(CollectionPermissionEnforcerService::class)->fieldGrantsForForm(request(), $collection);

            if ($legacyFields !== null) {
                $allowed->whereIn('field_key', array_keys(array_filter($legacyFields, fn (array $operations): bool => $operations['read'])));
            }

            $allowed->join('collections_fields', 'collections_fields.name', '=', 'access_authorized.field_key')
                ->whereColumn('collections_fields.id', 'collections_items_values.field_id')
                ->whereColumn('access_authorized.record_key', 'collections_items_values.item_id')
                ->where('collections_fields.collection_id', $collection->id)
                ->select('record_key');
            $valuesByItem = CollectionItemValue::query()->useWritePdo()->whereIntegerInRaw('item_id', $items->modelKeys())
                ->whereExists($allowed)->get()->groupBy('item_id');
        }

        foreach ($items as $item) {
            $values = $valuesByItem->get($item->id) ?? new ModelCollection;
            $item->setRelation('fieldValues', $values);
            $item->setRelation('perimeterFieldValues', $values);
        }
    }

    private function query(Collection $collection, string $resource, ?string $locale = null): ?QueryBuilder
    {
        $organisationId = $collection->getRawOriginal('organisation_id');
        $publicId = $collection->getRawOriginal('public_id');

        if (! is_string($organisationId) || ! is_string($publicId)) {
            return null;
        }

        $request = new PerimeterRequestData($resource, 'read', $organisationId, new ResourceScopeData('collection', $publicId));

        return $this->itemFilters->withRequestedLocale($locale, fn (): QueryBuilder => $this->perimeter->constraintFor($request)->query());
    }
}
