<?php

declare(strict_types=1);

namespace App\Data\Api;

/**
 * Identifies a key and collection whose visible rows change under filter intersection.
 */
final readonly class ApiKeyFilterImpactData
{
    /**
     * @param  array<string, mixed>  $keyFilter
     * @param  array<string, mixed>  $ownerFilter
     * @param  array<string, int>  $listingRowsLostByLocale
     */
    public function __construct(
        public string $keyPublicId,
        public string $collectionSlug,
        public array $keyFilter,
        public array $ownerFilter,
        public array $listingRowsLostByLocale,
        public int $detailRowsLost,
    ) {}
}
