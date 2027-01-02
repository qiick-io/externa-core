<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Models\Collection;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Collections\CollectionLocaleResolverService;
use App\Services\Collections\FieldConditionEvaluatorService;
use Illuminate\Database\Eloquent\Collection as ModelCollection;

/** Replays the released collection filters and compares them with the shared role predicate. */
final readonly class CollectionItemUpgradeImpactService
{
    /** Each locale lists at most this many lost item ids; the counts stay exact. */
    public const int MAX_SAMPLE_IDS = 100;

    public function __construct(
        private FieldConditionEvaluatorService $legacyConditions,
        private CollectionItemQueryService $queries,
        private CollectionItemValuesAssemblerService $values,
        private CollectionLocaleResolverService $locales,
    ) {}

    /**
     * Each filter set is a separate requirement, such as a key filter and its owner filter.
     *
     * @param  array<string, mixed>|null  $legacyFilter
     * @param  list<array<string, mixed>|null>|null  $futureFilters  Null means there is no future read grant.
     * @return array{listing: array<string, list<int>>, listing_counts: array<string, int>, detail: array<string, list<int>>, detail_total: int}
     */
    public function rowsLost(Collection $collection, ?array $legacyFilter, ?array $futureFilters): array
    {
        $listingLosses = [];
        $listingCounts = [];
        $detailLosses = [];
        $detailTotal = 0;
        $locales = $this->locales->allowedLocales();

        $collection->items()->with('fieldValues')->chunkById(250,
            function (ModelCollection $items) use ($collection, $legacyFilter, $futureFilters, $locales, &$listingLosses, &$listingCounts, &$detailLosses, &$detailTotal): void {
                $itemIds = array_values(array_map(intval(...), $items->modelKeys()));
                $legacyDetails = [];

                foreach ($items as $item) {
                    $item->setRelation('collection', $collection);
                    $values = $this->values->assemble($item);
                    $legacyDetails[$item->id] = false;

                    foreach (CollectionPermissionRulesService::itemFilterRuleGroups($legacyFilter) as $conditions) {
                        if ($this->legacyConditions->isMatchingRules($conditions, $values)) {
                            $legacyDetails[$item->id] = true;

                            break;
                        }
                    }
                }

                $detailLostItems = [];
                $legacyListing = $collection->items()->getQuery()->whereIntegerInRaw('collections_items.id', $itemIds);

                foreach ($locales as $locale) {
                    $listing = clone $legacyListing;
                    $this->queries->applyLegacyPermissionItemFilter($listing, $collection, $legacyFilter, $locale);
                    $visibleList = array_fill_keys($listing->pluck('collections_items.id')->all(), true);
                    $visibleAfter = $futureFilters === null ? [] : $this->visibleAfter($collection, $itemIds, $futureFilters, $locale);

                    foreach ($itemIds as $itemId) {
                        if (isset($visibleAfter[$itemId])) {
                            continue;
                        }

                        if (isset($visibleList[$itemId])) {
                            $listingCounts[$locale] = ($listingCounts[$locale] ?? 0) + 1;
                            if (count($listingLosses[$locale] ?? []) < self::MAX_SAMPLE_IDS) {
                                $listingLosses[$locale][] = $itemId;
                            }
                        }

                        if ($legacyDetails[$itemId]) {
                            $detailLostItems[$itemId] = true;
                            if (count($detailLosses[$locale] ?? []) < self::MAX_SAMPLE_IDS) {
                                $detailLosses[$locale][] = $itemId;
                            }
                        }
                    }
                }

                // Each item appears in one chunk only, so per-chunk distinct ids add up to the distinct total.
                $detailTotal += count($detailLostItems);
            });

        return ['listing' => $listingLosses, 'listing_counts' => $listingCounts, 'detail' => $detailLosses, 'detail_total' => $detailTotal];
    }

    /**
     * @param  list<int>  $itemIds
     * @param  list<array<string, mixed>|null>  $filters
     * @return array<int, true>
     */
    private function visibleAfter(Collection $collection, array $itemIds, array $filters, string $locale): array
    {
        $query = $collection->items()->getQuery()->whereIntegerInRaw('collections_items.id', $itemIds);

        foreach ($filters as $filter) {
            $this->queries->applyPermissionItemFilter($query, $collection, $filter, $locale);
        }

        return array_fill_keys($query->pluck('collections_items.id')->all(), true);
    }
}
