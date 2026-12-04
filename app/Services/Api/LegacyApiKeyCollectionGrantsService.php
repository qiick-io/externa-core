<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionPermission;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\ExternaResourceRegistryService;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceGrantInventoryData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\ResourceGrantInventoryService;
use RuntimeException;

/** Finds the key-role permissions that depended on the released Spatie-only owner fallback. */
final readonly class LegacyApiKeyCollectionGrantsService
{
    public function __construct(
        private EffectivePermissionResolverService $permissions,
        private ResourceGrantInventoryService $inventory,
    ) {}

    /** @return ModelCollection<int, CollectionPermission> */
    public function forKey(ApiKey $key): ModelCollection
    {
        $owner = $key->owner;

        if (! $key->isActive() || $key->getRawOriginal('oauth_client_id') !== null || ! $owner instanceof User || ! $owner->is_active
            || $key->role === null || $key->role->name === RoleEnum::SuperAdmin->value
            || $this->permissions->isSuperAdmin($owner)
            || ! $this->permissions->hasPermission($owner, PermissionEnum::CanShowCollections->value)) {
            return new ModelCollection;
        }

        $organisation = $key->getRawOriginal('organisation_id') ?? Organisation::DEFAULT_ID;
        if ($organisation !== ($owner->getRawOriginal('organisation_id') ?? Organisation::DEFAULT_ID)
            || $organisation !== ($key->role->getRawOriginal('organisation_id') ?? Organisation::DEFAULT_ID)) {
            return new ModelCollection;
        }

        // Any positive collection ACL put the owner on the explicit role path in 1.5.5.
        if (CollectionPermission::query()->whereIn('role_id', $this->permissions->effectiveRoleIds($owner))
            ->where('allowed', true)->exists()) {
            return new ModelCollection;
        }

        $canEdit = $this->permissions->hasPermission($owner, PermissionEnum::CanEditCollections->value);

        return CollectionPermission::query()->where('role_id', $key->role_id)->where('allowed', true)
            ->with('collection')->orderBy('id')->get()->filter(function (CollectionPermission $permission) use ($key, $organisation, $canEdit): bool {
                $collection = $permission->collection;
                $action = $permission->getAttribute('action');

                return $action instanceof CollectionPermissionActionEnum
                    && $collection instanceof Collection
                    && $collection->isActive()
                    && ($collection->getRawOriginal('organisation_id') ?? Organisation::DEFAULT_ID) === $organisation
                    && ($action === CollectionPermissionActionEnum::Read || $canEdit)
                    && $key->allowsCollectionAction($action)
                    && $key->allowsCollectionSlug($collection->slug);
            })->values();
    }

    /**
     * Derive credential-scoped grants from the retained role grants in issuance order.
     * The released import assigned slots by that order, so retries must preserve it.
     *
     * @return \Generator<int, ResourceGrantData>
     */
    public function deriveFallbackArms(ApiKey $key): \Generator
    {
        $source = ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE;
        $permissions = $this->forKey($key);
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
