<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Models\Collection;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Collections\CollectionLocaleResolverService;
use Illuminate\Database\Eloquent\Collection as ModelCollection;

/** Replays the released collection filters and compares them with complete item-filter witnesses. */
final readonly class CollectionItemUpgradeImpactService
{
    public function __construct(
        private CollectionPermissionRulesService $rules,
        private CollectionItemQueryService $queries,
        private CollectionItemValuesAssemblerService $values,
        private CollectionLocaleResolverService $locales,
    ) {}

    /**
     * An alternative must satisfy both released interpretations in the same locale and role.
     * Each filter set is a separate requirement, such as a key filter and its owner filter.
     *
     * @param  array<string, mixed>|null  $legacyFilter
     * @param  list<array<string, mixed>|null>|null  $futureFilters  Null means there is no future read grant.
     * @return array{listing: array<string, list<int>>, detail: array<string, list<int>>}
     */
    public function rowsLost(Collection $collection, ?array $legacyFilter, ?array $futureFilters): array
    {
        $listingLosses = [];
        $detailLosses = [];
        $locales = $this->locales->allowedLocales();

        $collection->items()->with('fieldValues')->chunkById(250,
            function (ModelCollection $items) use ($collection, $legacyFilter, $futureFilters, $locales, &$listingLosses, &$detailLosses): void {
                $itemIds = array_values(array_map(intval(...), $items->modelKeys()));
                $values = [];
                $legacyDetails = [];

                foreach ($items as $item) {
                    $item->setRelation('collection', $collection);
                    $values[$item->id] = $this->values->assemble($item);
                    $legacyDetails[$item->id] = $this->rules->isMatchingMergedItem(['fields' => [], 'item_filter' => $legacyFilter], $values[$item->id]);
                }

                $legacyListing = $collection->items()->getQuery()->whereIntegerInRaw('collections_items.id', $itemIds);

                foreach ($locales as $locale) {
                    $listing = clone $legacyListing;
                    $this->queries->applyLegacyPermissionItemFilter($listing, $collection, $legacyFilter, $locale);
                    $visibleList = array_fill_keys($listing->pluck('collections_items.id')->all(), true);
                    $visibleAfter = $futureFilters === null ? [] : $this->visibleAfter($collection, $itemIds, $values, $futureFilters, $locale);

                    foreach ($itemIds as $itemId) {
                        if (isset($visibleAfter[$itemId])) {
                            continue;
                        }

                        if (isset($visibleList[$itemId])) {
                            $listingLosses[$locale][] = $itemId;
                        }

                        if ($legacyDetails[$itemId]) {
                            $detailLosses[$locale][] = $itemId;
                        }
                    }
                }
            });

        return ['listing' => $listingLosses, 'detail' => $detailLosses];
    }

    /**
     * @param  list<int>  $itemIds
     * @param  array<int, array<string, mixed>>  $values
     * @param  list<array<string, mixed>|null>  $filters
     * @return array<int, true>
     */
    private function visibleAfter(Collection $collection, array $itemIds, array $values, array $filters, string $locale): array
    {
        $visible = array_fill_keys($itemIds, true);

        foreach ($filters as $filter) {
            $matching = [];

            foreach (CollectionPermissionRulesService::itemFilterRuleGroups($filter) as $conditions) {
                if ($conditions === []) {
                    $matching = $visible;

                    break;
                }

                $branch = ['logic' => 'and', 'rules' => $conditions];
                $candidates = $collection->items()->getQuery()->whereIntegerInRaw('collections_items.id', array_keys($visible));
                $this->queries->applyPermissionItemFilter($candidates, $collection, $branch, $locale);

                foreach ($candidates->pluck('collections_items.id') as $itemId) {
                    if ($this->rules->isMatchingMergedItem(['fields' => [], 'item_filter' => $branch], $values[$itemId])) {
                        $matching[$itemId] = true;
                    }
                }
            }

            $visible = $matching;

            if ($visible === []) {
                break;
            }
        }

        return $visible;
    }
}
