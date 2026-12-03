<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Data\Api\ApiAccessData;
use App\Data\Api\ApiKeyFilterImpactData;
use App\Data\Api\ApiKeyServiceRootPlanData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionPermission;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Collections\CollectionLocaleResolverService;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Compares legacy API visibility with filter intersection without modifying keys or grants.
 */
final class ApiKeyUpgradeReportService
{
    public function __construct(
        private readonly CollectionPermissionGuardService $collectionPermissions,
        private readonly CollectionPermissionEnforcerService $permissionEnforcer,
        private readonly CollectionPermissionRulesService $rules,
        private readonly CollectionItemQueryService $itemQuery,
        private readonly CollectionItemValuesAssemblerService $itemValues,
        private readonly CollectionLocaleResolverService $locales,
        private readonly EffectivePermissionResolverService $userPermissions,
        private readonly ApiKeyServiceRootSelectionService $serviceRoots,
    ) {}

    /** @return Generator<int, ApiKeyFilterImpactData> */
    public function filterImpacts(): Generator
    {
        $keys = $this->activeKeys()->with(['role', 'owner'])->lazyById();

        foreach ($keys as $key) {
            if (! ($key->role instanceof Role) || $key->role->name === RoleEnum::SuperAdmin->value) {
                continue;
            }

            $request = new Request;
            $request->attributes->set('apiAccess', new ApiAccessData('api_key', $key->role, $key));
            $grantedCollections = CollectionPermission::query()
                ->where('role_id', $key->role_id)
                ->where('action', CollectionPermissionActionEnum::Read->value)
                ->where('allowed', true)
                ->select('collection_id');

            foreach (Collection::query()->whereIn('id', $grantedCollections)->with('fields')->lazyById() as $collection) {
                if (! $this->permissionEnforcer->isCollectionReadable($request, $collection)) {
                    continue;
                }

                $keyRules = $this->collectionPermissions->rulesFor($key->role_id, $collection->id);
                $ownerRules = $this->collectionPermissions->rulesForUser($key->owner, $collection->id);
                $keyFilter = $keyRules['item_filter'] ?? null;
                $ownerFilter = $ownerRules['item_filter'] ?? null;
                $hasDifferentFilters = $keyFilter !== null && $ownerFilter !== null && $keyFilter !== $ownerFilter;

                if (! $hasDifferentFilters && ! $this->hasRepeatedFields($ownerFilter ?? $keyFilter)) {
                    continue;
                }

                $listingRowsLost = $this->listingRowsLost($collection, $keyFilter, $ownerFilter);
                $detailRowsLost = $keyFilter !== null && $ownerFilter !== null && $keyFilter !== $ownerFilter
                    ? $this->detailRowsLost($collection, $keyFilter, $ownerFilter)
                    : 0;

                if ($listingRowsLost !== [] || $detailRowsLost > 0) {
                    yield new ApiKeyFilterImpactData(
                        $key->uuid, $collection->slug, $keyFilter, $ownerFilter,
                        array_map(count(...), $listingRowsLost), $listingRowsLost, $detailRowsLost,
                    );
                }
            }
        }
    }

    /**
     * Externa 1.5.5 has one installation boundary, which becomes the default organisation.
     */
    public function defaultOrganisationServiceRoot(): ?ApiKeyServiceRootPlanData
    {
        $keys = $this->activeKeys()->whereNull('owner_id')->with('role')->orderBy('id')->get();

        return $this->serviceRootForKeys(array_values($keys->all()));
    }

    /** @param list<ApiKey> $keys Keys from the released installation's single default boundary. */
    public function serviceRootForKeys(array $keys): ?ApiKeyServiceRootPlanData
    {
        if ($keys === []) {
            return null;
        }

        $adminRoles = [RoleEnum::SuperAdmin->value, RoleEnum::Admin->value];
        $administrators = User::query()
            ->where('is_active', true)
            ->whereNotNull('email_verified_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->lazy()
            ->filter(fn (User $user): bool => array_intersect($adminRoles, $this->userPermissions->roleNamesFor($user)) !== []);

        // The released schema has no organisation owner row to prioritise.
        return $this->serviceRoots->select($keys, null, $administrators);
    }

    /** @return Builder<ApiKey> */
    private function activeKeys(): Builder
    {
        $keys = ApiKey::query()->whereNull('revoked_at')->where(function (Builder $window): void {
            $window->whereNull('expires_at')->orWhere('expires_at', '>=', now());
        });

        // OAuth grants share this table on newer builds. The 1.5.5 table has no OAuth column.
        if (Schema::hasColumn('api_keys', 'oauth_client_id')) {
            $keys->issuedKeys();
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>|null  $filter
     */
    private function hasRepeatedFields(?array $filter): bool
    {
        if ($filter === null) {
            return false;
        }

        if (isset($filter['_or']) && is_array($filter['_or'])) {
            return array_any($filter['_or'], fn (mixed $branch): bool => is_array($branch) && $this->hasRepeatedFields($branch));
        }

        $rules = $filter['rules'] ?? [];
        $fields = is_array($rules) ? array_column($rules, 'field') : [];

        return count($fields) !== count(array_unique($fields, SORT_STRING));
    }

    /**
     * @param  array<string, mixed>|null  $keyFilter
     * @param  array<string, mixed>|null  $ownerFilter
     * @return array<string, list<int>>
     */
    private function listingRowsLost(Collection $collection, ?array $keyFilter, ?array $ownerFilter): array
    {
        $rowsLostByLocale = [];

        foreach ($this->locales->allowedLocales() as $locale) {
            $legacyRows = $collection->items()->getQuery();
            $this->itemQuery->applyLegacyPermissionItemFilter($legacyRows, $collection, $ownerFilter ?? $keyFilter, $locale);
            $futureRows = $collection->items()->getQuery();
            $this->itemQuery->applyPermissionItemFilter($futureRows, $collection, $keyFilter, $locale);
            $this->itemQuery->applyPermissionItemFilter($futureRows, $collection, $ownerFilter, $locale);
            $itemKey = $legacyRows->getModel()->getQualifiedKeyName();
            $lost = $legacyRows->whereNotIn($itemKey, $futureRows->select($itemKey))->orderBy($itemKey)->pluck($itemKey)->all();

            if ($lost !== []) {
                $rowsLostByLocale[$locale] = array_values(array_map(intval(...), $lost));
            }
        }

        return $rowsLostByLocale;
    }

    /**
     * Detail endpoints use the in-memory evaluator, which can differ from listing SQL.
     *
     * @param  array<string, mixed>  $keyFilter
     * @param  array<string, mixed>  $ownerFilter
     */
    private function detailRowsLost(Collection $collection, array $keyFilter, array $ownerFilter): int
    {
        $items = $collection->items()->with('fieldValues')->lazyById();
        $lost = 0;

        foreach ($items as $item) {
            $item->setRelation('collection', $collection);
            $values = $this->itemValues->assemble($item);

            if ($this->rules->isMatchingMergedItem(['fields' => [], 'item_filter' => $ownerFilter], $values)
                && ! $this->rules->isMatchingMergedItem(['fields' => [], 'item_filter' => $keyFilter], $values)) {
                $lost++;
            }
        }

        return $lost;
    }
}
