<?php

declare(strict_types=1);

namespace App\Data\Api;

/**
 * Identifies a key and collection whose visible rows change under the new filter handling.
 */
final readonly class ApiKeyFilterImpactData
{
    /**
     * @param  array<string, mixed>|null  $keyFilter
     * @param  array<string, mixed>|null  $ownerFilter
     * @param  array<string, int>  $listingRowsLostByLocale
     * @param  array<string, list<int>>  $listingRowIdsLostByLocale  The first CollectionItemUpgradeImpactService::MAX_SAMPLE_IDS ids per locale.
     * @param  array<string, list<int>>  $detailRowIdsLostByLocale  The first CollectionItemUpgradeImpactService::MAX_SAMPLE_IDS ids per locale.
     */
    public function __construct(
        public string $keyPublicId,
        public string $collectionSlug,
        public ?array $keyFilter,
        public ?array $ownerFilter,
        public array $listingRowsLostByLocale,
        public array $listingRowIdsLostByLocale,
        public int $detailRowsLost,
        public array $detailRowIdsLostByLocale,
    ) {}
}
