<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Data\Api\ApiKeyServiceRootPlanData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionPermission;
use App\Models\File;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Collections\CollectionLocaleResolverService;

/**
 * Chooses the first eligible human covering the ownerless keys' legacy read access.
 */
final class ApiKeyServiceRootSelectionService
{
    public function __construct(
        private readonly EffectivePermissionResolverService $userPermissions,
        private readonly CollectionPermissionGuardService $collectionPermissions,
        private readonly CollectionPermissionRulesService $rules,
        private readonly CollectionItemQueryService $itemQuery,
        private readonly CollectionItemValuesAssemblerService $itemValues,
        private readonly CollectionLocaleResolverService $locales,
        private readonly FilePermissionGuardService $filePermissions,
    ) {}

    /**
     * The caller supplies admins in seniority order within the organisation.
     *
     * @param  list<ApiKey>  $keys  The active ownerless keys in the same organisation.
     * @param  iterable<User>  $administrators
     */
    public function select(array $keys, ?User $owner, iterable $administrators): ApiKeyServiceRootPlanData
    {
        $fallback = new ApiKeyServiceRootPlanData(null);

        foreach ($this->candidates($owner, $administrators) as $candidate) {
            $losses = $this->userPermissions->isSuperAdmin($candidate)
                ? []
                : $this->losses($keys, $this->userPermissions->effectiveRoleIds($candidate));
            $plan = new ApiKeyServiceRootPlanData($candidate->id, $losses);

            if ($plan->losses === []) {
                return $plan;
            }

            if ($fallback->rootUserId === null) {
                $fallback = $plan;
            }
        }

        return $fallback;
    }

    /**
     * Uses the preflight projection to report newly inaccessible rows and files at a replacement.
     *
     * @param  list<ApiKey>  $keys
     */
    public function replacementImpact(array $keys, User $previousRoot, User $proposedRoot): ApiKeyServiceRootPlanData
    {
        $previousLosses = $this->userPermissions->isSuperAdmin($previousRoot)
            ? [] : $this->losses($keys, $this->userPermissions->effectiveRoleIds($previousRoot));
        $proposedLosses = $this->userPermissions->isSuperAdmin($proposedRoot)
            ? [] : $this->losses($keys, $this->userPermissions->effectiveRoleIds($proposedRoot));
        $previousRows = [];

        foreach ($previousLosses as $loss) {
            $previousRows[$loss['keyPublicId']][$loss['resource']][$loss['collectionSlug'] ?? ''] = $loss['rowIds'];
        }

        $newLosses = [];

        foreach ($proposedLosses as $loss) {
            $lostPreviously = $previousRows[$loss['keyPublicId']][$loss['resource']][$loss['collectionSlug'] ?? ''] ?? [];
            $rowIds = array_values(array_diff($loss['rowIds'], $lostPreviously));

            if ($rowIds !== []) {
                $newLosses[] = [...$loss, 'rowIds' => $rowIds];
            }
        }

        return new ApiKeyServiceRootPlanData($proposedRoot->id, $newLosses);
    }

    /**
     * @param  iterable<User>  $administrators
     * @return iterable<User>
     */
    private function candidates(?User $owner, iterable $administrators): iterable
    {
        if ($owner !== null && $this->isEligible($owner)) {
            yield $owner;
        }

        foreach ($administrators as $administrator) {
            if ($administrator->id !== $owner?->id && $this->isEligible($administrator)) {
                yield $administrator;
            }
        }
    }

    private function isEligible(User $user): bool
    {
        return $user->is_active && ! $user->trashed() && $user->email_verified_at !== null;
    }

    /**
     * @param  list<ApiKey>  $keys
     * @param  list<int>  $rootRoleIds
     * @return list<array{keyPublicId: string, collectionSlug: string|null, resource: string, rowIds: list<int>}>
     */
    private function losses(array $keys, array $rootRoleIds): array
    {
        $losses = [];

        foreach ($keys as $key) {
            if (! ($key->role instanceof Role) || $key->role->name === RoleEnum::SuperAdmin->value) {
                continue;
            }

            if ($key->allowsCollectionAction(CollectionPermissionActionEnum::Read)) {
                $grantedCollections = CollectionPermission::query()
                    ->where('role_id', $key->role_id)
                    ->where('action', CollectionPermissionActionEnum::Read->value)
                    ->where('allowed', true)
                    ->select('collection_id');

                foreach (Collection::query()->whereIn('id', $grantedCollections)->with('fields')->lazyById() as $collection) {
                    if (! $key->allowsCollectionSlug($collection->slug)) {
                        continue;
                    }

                    $lostItems = $this->lostCollectionItems($collection, $key->role_id, $rootRoleIds);

                    if ($lostItems !== []) {
                        $losses[] = ['keyPublicId' => $key->uuid, 'collectionSlug' => $collection->slug, 'resource' => 'collection-items', 'rowIds' => $lostItems];
                    }
                }
            }

            $lostFiles = $this->lostFiles($key, $rootRoleIds);

            if ($lostFiles !== []) {
                $losses[] = ['keyPublicId' => $key->uuid, 'collectionSlug' => null, 'resource' => 'files', 'rowIds' => $lostFiles];
            }
        }

        return $losses;
    }

    /**
     * Require a read grant with its own item filter from one of the root's roles.
     * Legacy API lists and details resolve filters separately, so check both surfaces.
     *
     * @param  list<int>  $rootRoleIds
     * @return list<int>
     */
    private function lostCollectionItems(Collection $collection, int $keyRoleId, array $rootRoleIds): array
    {
        $keyRules = $this->collectionPermissions->rulesFor($keyRoleId, $collection->id);

        if ($keyRules === null) {
            return [];
        }

        $rootRules = [];

        foreach ($rootRoleIds as $roleId) {
            if ($this->collectionPermissions->allows($roleId, $collection->id, CollectionPermissionActionEnum::Read)) {
                $roleRules = $this->collectionPermissions->rulesFor($roleId, $collection->id);

                if ($roleRules !== null) {
                    $rootRules[] = $roleRules;
                }
            }
        }

        $rootFilter = $this->rules->merge($rootRules);
        $lost = [];

        foreach ($this->locales->allowedLocales() as $locale) {
            $legacyRows = $collection->items()->getQuery();
            $rowKey = $legacyRows->getModel()->getQualifiedKeyName();
            $this->itemQuery->applyLegacyPermissionItemFilter($legacyRows, $collection, $keyRules['item_filter'], $locale);

            if ($rootFilter !== null) {
                $rootRows = $collection->items()->getQuery()->select($rowKey);
                $this->itemQuery->applyPermissionItemFilter($rootRows, $collection, $rootFilter['item_filter'], $locale);
                $legacyRows->whereNotIn($rowKey, $rootRows);
            }

            foreach ($legacyRows->pluck($rowKey) as $rowId) {
                $lost[(int) $rowId] = true;
            }
        }

        foreach ($collection->items()->with('fieldValues')->lazyById() as $item) {
            $item->setRelation('collection', $collection);
            $values = $this->itemValues->assemble($item);

            if ($this->rules->isMatchingMergedItem($keyRules, $values)
                && ($rootFilter === null || ! $this->rules->isMatchingMergedItem($rootFilter, $values))) {
                $lost[$item->id] = true;
            }
        }

        $lostIds = array_keys($lost);
        sort($lostIds);

        return $lostIds;
    }

    /**
     * Private-file access needs a complete read and read-private role witness.
     *
     * @param  list<int>  $rootRoleIds
     * @return list<int>
     */
    private function lostFiles(ApiKey $key, array $rootRoleIds): array
    {
        if (! $key->allowsFileAction(FilePermissionActionEnum::Read)
            || ! $this->filePermissions->allows($key->role_id, FilePermissionActionEnum::Read)) {
            return [];
        }

        $rootCanRead = false;
        $rootCanReadPrivate = false;

        foreach ($rootRoleIds as $roleId) {
            if ($this->filePermissions->allows($roleId, FilePermissionActionEnum::Read)) {
                $rootCanRead = true;
                $rootCanReadPrivate = $rootCanReadPrivate || $this->filePermissions->allows($roleId, FilePermissionActionEnum::ReadPrivate);
            }
        }

        $lost = [];

        foreach (File::query()->lazyById() as $file) {
            if ($this->filePermissions->canReadFile($key->role_id, $file) && (! $rootCanRead || ($file->isEffectivelyPrivate() && ! $rootCanReadPrivate))) {
                $lost[] = $file->id;
            }
        }

        return $lost;
    }
}
