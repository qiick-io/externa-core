<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Support\Collection;
use Qiick\Access\Data\ResourceGrantInventoryData;
use Qiick\Access\Resources\ResourceGrantInventoryService;
use Qiick\Access\Resources\WriteResourceGrantAction;

/** Retires only the compatibility arms from the specified API key through Access's audited writer. */
final readonly class RevokeSpatieFallbackGrantsAction
{
    public function __construct(
        private WriteResourceGrantAction $grants,
        private ResourceGrantImportContextService $context,
        private ResourceGrantInventoryService $inventory,
    ) {}

    /** @return list<string> Public IDs of the compatibility grants found or revoked. */
    public function execute(string $keyPublicId, bool $isDryRun): array
    {
        if ($isDryRun) {
            return array_values($this->activeGrants($keyPublicId)->map(static fn (ResourceGrantInventoryData $arm): string => $arm->publicId)->all());
        }

        return $this->grants->withinTransaction(function () use ($keyPublicId): array {
            $revoked = [];

            foreach ($this->activeGrants($keyPublicId) as $arm) {
                $organisationId = $arm->grant->organisationId;

                if ($this->context->run(
                    (string) $organisationId,
                    fn (): bool => $this->grants->revoke($arm->publicId, $organisationId, 'legacy-key-compatibility-retired'),
                    compatibilityKeyPublicId: $keyPublicId,
                )) {
                    $revoked[] = $arm->publicId;
                }
            }

            return $revoked;
        });
    }

    /** @return Collection<int, ResourceGrantInventoryData> */
    private function activeGrants(string $keyPublicId): Collection
    {
        return $this->inventory->forSource(ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE, [$keyPublicId])
            ->whereNotNull('grant.organisationId')->whereNull('revokedAt');
    }
}
