<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Models\ApiKey;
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
        $organisationId = ApiKey::query()->useWritePdo()->where('uuid', $keyPublicId)->value('organisation_id');

        if (! is_string($organisationId)) {
            return [];
        }

        if ($isDryRun) {
            return array_values($this->activeGrants($organisationId, $keyPublicId)->map(static fn (ResourceGrantInventoryData $arm): string => $arm->publicId)->all());
        }

        return $this->grants->withinTransaction(function () use ($organisationId, $keyPublicId): array {
            $revoked = [];

            foreach ($this->activeGrants($organisationId, $keyPublicId) as $arm) {
                if ($this->context->run(
                    $organisationId,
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
    private function activeGrants(string $organisationId, string $keyPublicId): Collection
    {
        return $this->inventory->forSource($organisationId, ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE, [$keyPublicId])
            ->whereNull('revokedAt');
    }
}
