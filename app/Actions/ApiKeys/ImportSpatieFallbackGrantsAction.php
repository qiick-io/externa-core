<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Models\ApiKey;
use App\Services\Api\LegacyApiKeyCollectionGrantsService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Database\Eloquent\Builder;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceGrantInventoryData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\ResourceGrantInventoryService;
use Qiick\Access\Resources\WriteResourceGrantAction;
use RuntimeException;

/** Captures a released key's fallback arms in the owner's lane without granting the session those arms. */
final readonly class ImportSpatieFallbackGrantsAction
{
    public function __construct(
        private LegacyApiKeyCollectionGrantsService $legacyGrants,
        private ResourceGrantImportContextService $context,
        private WriteResourceGrantAction $grants,
        private ResourceGrantInventoryService $inventory,
    ) {}

    /** Run under the upgrade writer fence. A transaction covers the entire key and its audit. */
    public function execute(): int
    {
        $imported = 0;

        foreach (ApiKey::query()->issuedKeys()->whereNotNull('owner_id')->whereNotNull('owner_principal_id')
            ->whereNull('revoked_at')->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->lazyById(250) as $key) {
            $imported += $this->grants->withinTransaction(function () use ($key): int {
                return $this->importKey(ApiKey::query()->lockForUpdate()->findOrFail($key->id));
            });
        }

        return $imported;
    }

    private function importKey(ApiKey $key): int
    {
        $source = ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE;
        // A retired arm retains its source slot, so a migration retry cannot resurrect it.
        if ($this->inventory->sourceSlots($source, $key->uuid) !== []) {
            return 0;
        }

        $organisation = $key->organisation_id;
        $owner = $key->owner_principal_id;

        if ($organisation === null || $owner === null) {
            return 0;
        }

        return $this->context->run($organisation, function () use ($key, $owner, $source): int {
            $grantIds = [];

            foreach ($this->derive($key) as $grant) {
                $grantIds[] = $this->grants->create($grant, isProvisioning: true);
            }

            if ($grantIds !== []) {
                activity('access')->event('api_key_spatie_fallback_imported')->performedOn($key)->withProperties([
                    'api_key_public_id' => $key->uuid,
                    'owner_principal_id' => $owner,
                    'grant_public_ids' => $grantIds,
                    'source' => $source,
                ])->log('Existing API key collection access preserved');
            }

            return count($grantIds);
        });
    }

    /** @return \Generator<int, ResourceGrantData> */
    public function derive(ApiKey $key): \Generator
    {
        $source = ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE;
        $permissions = $this->legacyGrants->forKey($key);
        $organisation = $key->organisation_id;
        $owner = $key->owner_principal_id;

        if ($permissions->isEmpty() || $organisation === null || $owner === null) {
            return;
        }

        $roleArms = $this->inventory->forSource(ExternaResourceRegistryService::COLLECTION_ROLE_SOURCE, array_values($permissions->pluck('public_id')->all()))
            ->whereNull('revokedAt')->filter(static fn (ResourceGrantInventoryData $arm): bool => $arm->grant->organisationId === $organisation
                && $arm->grant->subjectKind === GrantSubjectEnum::Role && $arm->grant->subject === $key->role_id
                && $arm->grant->effect === GrantEffectEnum::Allow)->values();

        $armsByPermission = $roleArms->groupBy('grant.sourcePublicId');

        foreach ($permissions as $permission) {
            $resourceTypes = $armsByPermission->get($permission->public_id)?->pluck('grant.resourceType')->all() ?? [];

            if (! in_array(ExternaResourceRegistryService::COLLECTIONS, $resourceTypes, true)
                || ! in_array(ExternaResourceRegistryService::ITEMS, $resourceTypes, true)) {
                throw new RuntimeException("Missing staged role grant for API key {$key->uuid} and permission {$permission->public_id}.");
            }
        }

        foreach ($roleArms as $slot => $roleArm) {
            $grant = $roleArm->grant;

            if ($grant->scope->kind !== 'collection' || $grant->bundleVersion !== null) {
                throw new RuntimeException("Invalid staged role grant for API key {$key->uuid}.");
            }

            yield new ResourceGrantData(
                GrantSubjectEnum::Principal,
                $owner,
                $organisation,
                $grant->resourceType,
                $grant->scope,
                $grant->actionKey,
                GrantEffectEnum::Allow,
                [...$grant->constraints, ExternaResourceRegistryService::COMPATIBILITY_KEY => ['version' => 1, 'operator' => 'equals', 'value' => $key->uuid]],
                source: $source,
                sourcePublicId: $key->uuid,
                sourceSlot: $slot,
                sourceRevision: 1,
            );
        }

    }
}
