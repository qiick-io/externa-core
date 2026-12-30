<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Actions\ApiKeys\ReplaceApiKeyServicePrincipalAction;
use App\Data\Api\ApiAccessData;
use App\Data\Api\ApiKeyFilterImpactData;
use App\Data\Api\ApiKeyServiceRootPlanData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionPermission;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\CollectionReadPerimeterService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Collections\CollectionLocaleResolverService;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\Principals\Principal;
use RuntimeException;

/**
 * Compares legacy API visibility with filter intersection without modifying keys or grants.
 */
final class ApiKeyUpgradeReportService
{
    public function __construct(
        private readonly CollectionPermissionGuardService $collectionPermissions,
        private readonly CollectionPermissionEnforcerService $permissionEnforcer,
        private readonly CollectionItemUpgradeImpactService $itemImpact,
        private readonly EffectivePermissionResolverService $userPermissions,
        private readonly ApiKeyServiceRootSelectionService $serviceRoots,
        private readonly LegacyApiKeyCollectionGrantsService $legacyCollectionGrants,
    ) {}

    /**
     * Compare row sets without returning protected item contents or updating key usage.
     *
     * @return Generator<int, array{keyPublicId: string, collectionSlug: string, locale: string, compatibilityOnly: int, stagedOnly: int}>
     */
    public function shadowCollectionReads(): Generator
    {
        $request = app(Request::class);
        $previousAccess = $request->attributes->get('apiAccess');
        $organisations = app(OrganisationScopeService::class);
        $perimeter = app(CollectionReadPerimeterService::class);
        $locales = app(CollectionLocaleResolverService::class)->allowedLocales();

        foreach ($this->activeKeys()->with(['role', 'owner'])->lazyById(250) as $key) {
            if (! $key->role instanceof Role || $key->organisation_id === null
                || ! $key->allowsCollectionAction(CollectionPermissionActionEnum::Read)) {
                continue;
            }

            $collections = Collection::query()->active()->where('organisation_id', $key->organisation_id)->lazyById(250);

            foreach ($collections as $collection) {
                if (! $key->allowsCollectionSlug($collection->slug)) {
                    continue;
                }

                foreach ($locales as $locale) {
                    $request->attributes->set('apiAccess', new ApiAccessData('api_key', $key->role, $key));

                    try {
                        [$compatibilityOnly, $stagedOnly] = $organisations->runInOrganisation(
                            $key->organisation_id,
                            function () use ($request, $perimeter, $collection, $locale): array {
                                $legacy = $collection->items()->getQuery()->useWritePdo()->select('collections_items.id');
                                $typed = clone $legacy;
                                $this->permissionEnforcer->constrainReadableItems($request, $collection, $legacy, $locale);
                                $perimeter->constrainItems($typed, $collection, $locale);

                                return [
                                    (clone $legacy)->whereNotIn('collections_items.id', $typed)->count(),
                                    (clone $typed)->whereNotIn('collections_items.id', $legacy)->count(),
                                ];
                            },
                        );
                    } finally {
                        $request->attributes->set('apiAccess', $previousAccess);
                    }

                    if ($compatibilityOnly !== 0 || $stagedOnly !== 0) {
                        yield [
                            'keyPublicId' => $key->uuid,
                            'collectionSlug' => $collection->slug,
                            'locale' => $locale,
                            'compatibilityOnly' => $compatibilityOnly,
                            'stagedOnly' => $stagedOnly,
                        ];
                    }
                }
            }
        }
    }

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

                $keyRules = $this->collectionPermissions->rulesFor($key->role_id, $collection->id, CollectionPermissionActionEnum::Read);
                $ownerRules = $this->collectionPermissions->rulesForUser($key->owner, $collection->id, CollectionPermissionActionEnum::Read);
                $keyFilter = $keyRules['item_filter'] ?? null;
                $ownerFilter = $ownerRules['item_filter'] ?? null;
                if ($keyFilter === null && $ownerFilter === null) {
                    continue;
                }

                $legacyOwnerRules = $this->collectionPermissions->rulesForUser($key->owner, $collection->id, CollectionPermissionActionEnum::Read, isLegacy: true);
                $legacyKeyRules = $this->collectionPermissions->rulesFor($key->role_id, $collection->id, CollectionPermissionActionEnum::Read, isLegacy: true);
                $legacyFilter = $legacyOwnerRules['item_filter'] ?? $legacyKeyRules['item_filter'] ?? null;
                $lost = $this->itemImpact->rowsLost($collection, $legacyFilter, [$keyFilter, $ownerFilter]);

                if ($lost['listing'] !== [] || $lost['detail'] !== []) {
                    yield new ApiKeyFilterImpactData(
                        $key->uuid, $collection->slug, $keyFilter, $ownerFilter,
                        array_map(count(...), $lost['listing']), $lost['listing'],
                        count(array_unique(array_merge(...array_values($lost['detail'])))), $lost['detail'],
                    );
                }
            }
        }
    }

    /** @return Generator<int, array{keyPublicId: string, collectionSlug: string, action: string, filter?: array<string, mixed>, actionLost?: true}> */
    public function prospectiveWrites(?int $plannedRootId): Generator
    {
        $actions = [CollectionPermissionActionEnum::Create, CollectionPermissionActionEnum::Update, CollectionPermissionActionEnum::Delete];
        $plannedRoot = $plannedRootId === null ? null : User::query()->find($plannedRootId);

        foreach ($this->activeKeys()->with(['role', 'owner'])->lazyById(250) as $key) {
            if (! $key->role instanceof Role || $key->role->name === RoleEnum::SuperAdmin->value
                || ! $key->allowsCollectionAction(CollectionPermissionActionEnum::Update)) {
                continue;
            }

            $current = new Request;
            $current->attributes->set('apiAccess', new ApiAccessData('api_key', $key->role, $key));
            $proposed = clone $key;
            if ($plannedRoot instanceof User && $key->owner_id === null && $key->getRawOriginal('owner_principal_id') === null) {
                $proposed->owner_id = $plannedRoot->id;
                $proposed->setRelation('owner', $plannedRoot);
            }

            $request = new Request;
            $request->attributes->set('apiAccess', new ApiAccessData('api_key', $key->role, $proposed));
            $permissions = CollectionPermission::query()->where('role_id', $key->role_id)->where('allowed', true)
                ->whereIn('action', array_column($actions, 'value'))->with('collection')->lazyById(250);

            foreach ($permissions as $permission) {
                $collection = $permission->collection;
                $action = $permission->getAttribute('action');

                if (! $collection instanceof Collection || ! $collection->isActive() || ! $action instanceof CollectionPermissionActionEnum
                    || ! $this->permissionEnforcer->allowsCollectionAction($current, $collection, $action)) {
                    continue;
                }

                $entry = ['keyPublicId' => $key->uuid, 'collectionSlug' => $collection->slug, 'action' => $action->value];
                if (! $this->permissionEnforcer->allowsCollectionAction($request, $collection, $action)) {
                    yield [...$entry, 'actionLost' => true];
                } elseif ($action !== CollectionPermissionActionEnum::Delete) {
                    $filter = $this->permissionEnforcer->credentialWriteFilter($collection, $request, $action);
                    if ($filter !== null) {
                        yield [...$entry, 'filter' => $filter];
                    }
                }
            }
        }
    }

    /**
     * Externa 1.5.5 has one installation boundary, which becomes the default organisation.
     */
    public function defaultOrganisationServiceRoot(): ?ApiKeyServiceRootPlanData
    {
        $pending = $this->activeKeys()->whereNull('owner_id')->with('role');
        $existing = null;
        if (Schema::hasColumn('api_keys', 'owner_principal_id')) {
            $pending->whereNull('owner_principal_id');
            $existing = $this->importedServicePrincipal(Organisation::DEFAULT_ID);
        }

        $keys = $pending->lazyById(100);
        if ($keys->isEmpty()) {
            return null;
        }

        if ($existing === null) {
            return $this->serviceRootForKeys($keys);
        }

        $principal = $existing->owner()->active()->first();
        $root = $principal?->user_id === null ? null : $this->usersInOrganisation(Organisation::DEFAULT_ID)->find($principal->user_id);

        return $root === null || ! $this->isEligibleServiceRoot($root)
            ? new ApiKeyServiceRootPlanData(null)
            : $this->serviceRoots->select($keys, $root, []);
    }

    /** @return Generator<int, array{keyPublicId: string, collectionSlug: string, action: string}> */
    public function spatieFallbackGrants(): Generator
    {
        foreach ($this->activeKeys()->whereNotNull('owner_id')->with(['owner', 'role'])->lazyById(250) as $key) {
            foreach ($this->legacyCollectionGrants->forKey($key) as $permission) {
                $action = $permission->getAttribute('action');
                if ($permission->collection instanceof Collection && $action instanceof CollectionPermissionActionEnum) {
                    yield [
                        'keyPublicId' => $key->uuid,
                        'collectionSlug' => $permission->collection->slug,
                        'action' => $action->value,
                    ];
                }
            }
        }
    }

    /** @return Generator<int, array{keyPublicId: string, ownerUserId: int}> */
    public function unverifiedOwners(): Generator
    {
        $keys = $this->activeKeys()
            ->whereHas('owner', fn (Builder $owner) => $owner->where('is_active', true)->whereNull('email_verified_at'))
            ->whereHas('role', fn (Builder $role) => $role->where('name', '!=', RoleEnum::SuperAdmin->value))
            ->lazyById(250);

        foreach ($keys as $key) {
            if ($key->owner_id !== null && $key->grantedScopes() !== []) {
                yield ['keyPublicId' => $key->uuid, 'ownerUserId' => $key->owner_id];
            }
        }
    }

    /** @param iterable<ApiKey> $keys Re-iterable active keys from one organisation. */
    public function serviceRootForKeys(iterable $keys, string $organisation = Organisation::DEFAULT_ID, bool $shouldReportLosses = true): ApiKeyServiceRootPlanData
    {
        $administrators = $this->usersInOrganisation($organisation)
            ->where('is_active', true)
            ->whereNotNull('email_verified_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->lazy()
            ->filter($this->isEligibleServiceRoot(...));

        // The released schema has no organisation owner row to prioritise.
        return $this->serviceRoots->select($keys, null, $administrators, $shouldReportLosses);
    }

    /** @return Builder<User> */
    public function usersInOrganisation(string $organisation): Builder
    {
        $users = User::query();
        if (Schema::hasTable('organisation_user')) {
            app(OrganisationScopeService::class)->whereMember($users, $organisation);
        } elseif ($organisation !== Organisation::DEFAULT_ID) {
            $users->whereKey([]);
        }

        return $users;
    }

    public function isEligibleServiceRoot(User $user): bool
    {
        return $user->is_active && ! $user->trashed() && $user->email_verified_at !== null
            && array_intersect([RoleEnum::SuperAdmin->value, RoleEnum::Admin->value], $this->userPermissions->roleNamesFor($user)) !== [];
    }

    public function importedServicePrincipal(string $organisation): ?Principal
    {
        $services = Principal::query()->forOrganisation($organisation)->where('type', 'service')->active()
            ->where('metadata->provenance', ReplaceApiKeyServicePrincipalAction::PROVENANCE)->limit(2)->get();

        if ($services->count() > 1) {
            throw new RuntimeException("Organisation {$organisation} already has more than one imported API key service principal.");
        }

        return $services->first();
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
}
