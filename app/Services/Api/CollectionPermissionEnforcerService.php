<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Data\Api\ApiAccessData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\CollectionPermission;
use App\Models\User;
use App\Services\Authorization\CollectionReadPerimeterService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\ResourceGrantRollbackService;
use App\Services\Collections\CollectionItemQueryService;
use App\Services\Collections\CollectionLocaleResolverService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Apply field ACL + item_filter rules for API (role) and admin (user roles).
 */
class CollectionPermissionEnforcerService
{
    public function __construct(
        private CollectionPermissionGuardService $guard,
        private CollectionPermissionRulesService $rulesService,
        private CollectionItemQueryService $itemQueryService,
        private CollectionLocaleResolverService $locales,
        private CollectionReadPerimeterService $readPerimeter,
        private ResourceGrantRollbackService $rollback,
    ) {}

    /**
     * The field and item rules for one action, from the roles that grant that action.
     *
     * @return array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}|null
     */
    public function resolveRules(
        Request $request,
        Collection $collection,
        CollectionPermissionActionEnum $action = CollectionPermissionActionEnum::Read,
    ): ?array {
        $access = $request->attributes->get('apiAccess');
        if ($access instanceof ApiAccessData) {
            $keyRules = $this->guard->rulesFor($access->roleId(), (int) $collection->id, $action);
            if (! $access->hasResourceOwner()) {
                return $keyRules;
            }

            $owner = $access->resourceOwner();
            $ownerRules = $this->guard->rulesForUser($owner, (int) $collection->id, $action);
            if ($keyRules === null || $ownerRules === null) {
                return null;
            }

            return $this->intersectNormalizedRules($keyRules, $ownerRules);
        }

        $user = $request->user();
        if ($user instanceof User) {
            return $this->guard->rulesForUser($user, (int) $collection->id, $action);
        }

        return null;
    }

    /**
     * Field ACL map for admin item forms, or null when unrestricted
     * (super-admin / Spatie-only access / empty fields map).
     *
     * Each flag comes from the roles that grant its action; an action nobody grants is false.
     *
     * @return array<string, array{read: bool, create: bool, update: bool}>|null
     */
    public function fieldGrantsForForm(Request $request, Collection $collection): ?array
    {
        $rules = [];
        $isScoped = $this->isAclScopedActor($request);
        $isRestricted = $isScoped && $this->resolveRules($request, $collection) === null;

        foreach ([CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Create, CollectionPermissionActionEnum::Update] as $action) {
            $rules[$action->value] = $this->resolveRules($request, $collection, $action);
            $isRestricted = $isRestricted || ($rules[$action->value]['fields'] ?? []) !== [];
        }

        if (! $isRestricted) {
            return null;
        }

        $names = $collection->relationLoaded('fields') ? $collection->fields->pluck('name') : $collection->fields()->pluck('name');
        $isAllowed = fn (string $name, string $operation): bool => $rules[$operation] === null
            ? ! $isScoped
            : $this->rulesService->isFieldAllowed($rules[$operation], $name, $operation);
        $grants = [];

        foreach ($names as $name) {
            $name = (string) $name;
            $grants[$name] = [
                'read' => $isAllowed($name, 'read'),
                'create' => $isAllowed($name, 'create'),
                'update' => $isAllowed($name, 'update'),
            ];
        }

        return $grants;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function stripData(Request $request, Collection $collection, array $data): array
    {
        $rules = $this->resolveRules($request, $collection);
        if ($rules === null) {
            // A role on this collection that does not grant Read shows no values at all.
            return $this->isAclScopedActor($request) ? [] : $data;
        }

        return $this->rulesService->stripUnreadableFields($rules, $data);
    }

    /**
     * The values of one item for the answer to a write. A role may change items it cannot read, so
     * the item is checked as it is now stored, and an unreadable one shows no values.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function readableItemData(Request $request, Collection $collection, CollectionItem $item, array $data): array
    {
        return $this->isItemReadable($request, $collection, $item) ? $this->stripData($request, $collection, $data) : [];
    }

    /** Whether every value of every item is readable, so a result computed over all of them reveals nothing. */
    public function hasUnrestrictedRead(Request $request, Collection $collection): bool
    {
        if ($this->readPerimeter->isEnabled()) {
            return false;
        }

        $rules = $this->resolveRules($request, $collection);

        return $rules === null ? ! $this->isAclScopedActor($request) : $rules['fields'] === [] && $rules['item_filter'] === null;
    }

    /**
     * Whether the actor may extend an existing collection from an entry point that only checked the
     * global create permission, such as a collection pack or an import.
     */
    public function canExtendCollection(Request $request, Collection $collection): bool
    {
        return $this->hasGlobalPermission($request, PermissionEnum::CanEditCollections)
            && $this->allowsWithinCollectionGrants($request, $collection, CollectionPermissionActionEnum::Read)
            && $this->allowsWithinCollectionGrants($request, $collection, CollectionPermissionActionEnum::Update);
    }

    /** Whether the user holds the permission, or for an API key both its owner and its role. */
    public function hasGlobalPermission(Request $request, PermissionEnum $permission): bool
    {
        $access = $request->attributes->get('apiAccess');
        $user = $access instanceof ApiAccessData ? $access->resourceOwner() : $request->user();

        return $user instanceof User
            && app(EffectivePermissionResolverService::class)->hasPermission($user, $permission->value)
            && (! $access instanceof ApiAccessData || $access->role->permissions->contains('name', $permission->value));
    }

    /** Whether the actor may read the values of this field, by the same rule as {@see stripData()}. */
    public function isFieldReadable(Request $request, Collection $collection, string $fieldName): bool
    {
        return $this->stripData($request, $collection, [$fieldName => true]) !== [];
    }

    /**
     * Whether the actor may convert a field. A conversion reads and rewrites the value of every
     * item, so an item filter or a field rule that hides part of them rules it out.
     */
    public function canConvertField(Request $request, Collection $collection, string $fieldName): bool
    {
        foreach ([CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Update] as $action) {
            $rules = $this->resolveRules($request, $collection, $action);

            if ($rules === null ? $this->isAclScopedActor($request)
                : $rules['item_filter'] !== null || ! $this->rulesService->isFieldAllowed($rules, $fieldName, $action->value)) {
                return false;
            }
        }

        return true;
    }

    public function assertItemReadable(Request $request, Collection $collection, CollectionItem $item): void
    {
        if (! $this->isItemReadable($request, $collection, $item)) {
            abort(404);
        }
    }

    /**
     * Hard collection action gate for admin (and reusable for API actors).
     *
     * Super-admin: allow. Users with any collection_permissions grant: require a matching
     * grant on this collection + action. Spatie-only users (no collection_permissions
     * anywhere): keep today's behaviour (Spatie middleware already gated the route).
     */
    public function assertCollectionAction(
        Request $request,
        Collection $collection,
        CollectionPermissionActionEnum $action,
    ): void {
        if ($this->allowsCollectionAction($request, $collection, $action)) {
            return;
        }

        abort(403, __('This action is unauthorized for the collection.'));
    }

    /**
     * Soft collection action check (API role grant ∩ key scopes, or admin user grant / Spatie-only).
     *
     * For API keys, scopes only narrow the role: the collection_slugs allowlist and the
     * `collections:read` / `collections:write` scope.
     * Relation includes and item readability share this gate via {@see isItemReadable()}.
     */
    public function allowsCollectionAction(
        Request $request,
        Collection $collection,
        CollectionPermissionActionEnum $action,
    ): bool {
        $access = $request->attributes->get('apiAccess');

        if ($this->readPerimeter->isEnabled()
            && ($action !== CollectionPermissionActionEnum::Read || ! $this->readPerimeter->allowsCollection($collection))) {
            return false;
        }

        if ($access instanceof ApiAccessData) {
            return $this->allowsCredentialAcl($access, $collection, $action);
        }

        $user = $request->user();
        if (! $user instanceof User) {
            return false;
        }

        return $this->userAllowsCollectionAction($user, $collection, $action);
    }

    /**
     * Role ACL, scopes and owner ceiling shared by live requests and issuance previews.
     * Live requests also check the persisted resource grant when the read lane is enabled.
     */
    public function allowsCredentialAcl(ApiAccessData $access, Collection $collection, CollectionPermissionActionEnum $action): bool
    {
        if (! $this->guard->allows($access->roleId(), (int) $collection->id, $action)) {
            return false;
        }

        $apiKey = $access->apiKey;

        if ($apiKey === null) {
            return true;
        }

        if (! $apiKey->allowsCollectionSlug((string) $collection->slug)
            || ! $apiKey->allowsCollectionAction($action)
            || $this->rollback->deniesCredentialCollection($apiKey, $collection, $action)) {
            return false;
        }

        if (! $access->hasResourceOwner()) {
            return true;
        }

        $owner = $access->resourceOwner();

        return $owner instanceof User && $owner->is_active && ! $owner->trashed()
            && $this->userAllowsCollectionAction($owner, $collection, $action);
    }

    /**
     * Whether the actor's collection grants leave room for the action, such as a change to the
     * collection's settings, fields or layout.
     *
     * The caller has already checked the global permission. Once a role holds grants on some
     * collections, the actor also needs the matching grant on this one; a role without any
     * collection grant keeps the reach of its global permission. Under an API key both the key's
     * role and its owner must pass.
     */
    public function allowsWithinCollectionGrants(
        Request $request,
        Collection $collection,
        CollectionPermissionActionEnum $action,
    ): bool {
        $access = $request->attributes->get('apiAccess');
        $user = $request->user();

        if ($access instanceof ApiAccessData) {
            $apiKey = $access->apiKey;
            $isRoleScoped = $this->guard->matrixForRole($access->roleId()) !== [];

            if ($apiKey === null
                || ! $apiKey->allowsCollectionSlug((string) $collection->slug)
                || ! $apiKey->allowsCollectionAction($action)
                || $this->rollback->deniesCredentialCollection($apiKey, $collection, $action)
                || ($isRoleScoped && ! $this->guard->allows($access->roleId(), (int) $collection->id, $action))) {
                return false;
            }

            $user = $access->resourceOwner();
        }

        if (! $user instanceof User || ! $this->userHasAnyCollectionGrant($user)) {
            return $user instanceof User;
        }

        $isPerimeterOpen = ! $this->readPerimeter->isEnabled()
            || ($action === CollectionPermissionActionEnum::Read && $this->readPerimeter->allowsCollection($collection));

        return $isPerimeterOpen && $this->userAllowsCollectionAction($user, $collection, $action);
    }

    /**
     * Soft collection Read check (API role grant or admin user Read / Spatie-only).
     */
    public function isCollectionReadable(Request $request, Collection $collection): bool
    {
        return $this->allowsCollectionAction($request, $collection, CollectionPermissionActionEnum::Read);
    }

    /** Apply the collection Read gate before pagination, so totals cannot disclose hidden rows.
     *
     * @param  Builder<Collection>  $collections
     */
    public function constrainReadableCollections(Request $request, Builder $collections): void
    {
        if ($this->readPerimeter->isEnabled()) {
            $this->readPerimeter->constrainCollections($collections);
        }

        $access = $request->attributes->get('apiAccess');
        if (! $access instanceof ApiAccessData) {
            $this->constrainUserCollectionReads($collections, $request->user());

            return;
        }

        $collections->whereIn('collections.id', $this->collectionGrants([$access->roleId()])
            ->where('action', CollectionPermissionActionEnum::Read)->select('collection_id'));
        $key = $access->apiKey;
        if ($key === null) {
            return;
        }

        if (! $key->allowsCollectionAction(CollectionPermissionActionEnum::Read)) {
            $collections->whereKey([]);

            return;
        }

        $slugs = $key->normalizedCollectionSlugs();
        if ($slugs !== null) {
            // Compare against a strict collation so an accent-insensitive database never widens the key's allowlist.
            $slug = match ($collections->getModel()->getConnection()->getDriverName()) {
                'mysql', 'mariadb' => 'BINARY LOWER(collections.slug)',
                'pgsql' => 'LOWER(collections.slug COLLATE "C")',
                default => 'LOWER(collections.slug) COLLATE BINARY',
            };
            $collections->whereIn(new Expression($slug), $slugs);
        }

        $this->rollback->excludeCredentialCollectionDenials($collections, $key, CollectionPermissionActionEnum::Read);
        if ($access->hasResourceOwner()) {
            $owner = $access->resourceOwner();
            $this->constrainUserCollectionReads($collections, $owner instanceof User && $owner->is_active && ! $owner->trashed() ? $owner : null);
        }
    }

    /** @param Builder<Collection> $collections */
    private function constrainUserCollectionReads(Builder $collections, mixed $user): void
    {
        if (! $user instanceof User) {
            $collections->whereKey([]);

            return;
        }

        $resolver = app(EffectivePermissionResolverService::class);
        if ($resolver->isSuperAdmin($user)) {
            return;
        }

        $grants = $this->collectionGrants($resolver->effectiveRoleIds($user));
        $readGrants = (clone $grants)->where('action', CollectionPermissionActionEnum::Read)->select('collection_id');
        $hasGlobalRead = $resolver->hasPermission($user, PermissionEnum::CanShowCollections->value);

        // Check for ACL scoping in the catalog query so both grant checks use the same snapshot.
        $collections->where(function (Builder $query) use ($grants, $readGrants, $hasGlobalRead): void {
            $query->whereIn('collections.id', $readGrants);

            if ($hasGlobalRead) {
                $query->orWhereNotExists($grants);
            }
        });
    }

    /**
     * @param  list<int>  $roleIds
     * @return Builder<CollectionPermission>
     */
    private function collectionGrants(array $roleIds): Builder
    {
        return CollectionPermission::query()->whereIntegerInRaw('role_id', $roleIds)->where('allowed', true);
    }

    /**
     * Soft readability check (collection Read grant + item_filter). Does not abort.
     */
    public function isItemReadable(Request $request, Collection $collection, CollectionItem $item, ?string $locale = null): bool
    {
        if ($item->collection_id !== $collection->id || ! $item->exists) {
            return false;
        }

        $query = $item->newQuery()->whereKey($item->id);
        $this->constrainReadableItems($request, $collection, $query, $locale);

        return $query->exists();
    }

    /**
     * Apply the collection Read gate and item filter together before loading a batch of items.
     *
     * @param  Builder<CollectionItem>  $query
     */
    public function constrainReadableItems(Request $request, Collection $collection, Builder $query, ?string $locale = null): void
    {
        if (! $this->isCollectionReadable($request, $collection)) {
            $query->whereKey([]);

            return;
        }

        $rules = $this->resolveRules($request, $collection);
        if ($rules === null) {
            $query->whereKey([]);

            return;
        }

        $query->where($query->getModel()->qualifyColumn('collection_id'), $collection->id);
        $this->applyItemFilterToQuery($request, $collection, $query, $locale);
    }

    /**
     * @param  array<string, mixed>  $normalizedDraft
     */
    public function isDraftReadable(Request $request, Collection $collection, array $normalizedDraft, string $locale): bool
    {
        if ($this->readPerimeter->isEnabled()) {
            return false;
        }

        $rules = $this->resolveRules($request, $collection);

        return $rules !== null
            && $this->isCollectionReadable($request, $collection)
            && $this->rulesService->isMatchingMergedItem($rules, $collection, $normalizedDraft, $locale);
    }

    /** @return array<string, mixed>|null The effective item filter of the authenticated credential for this write. */
    public function credentialWriteFilter(Collection $collection, ?Request $request, CollectionPermissionActionEnum $action): ?array
    {
        $request ??= app()->bound('request') ? request() : null;

        if ($request === null) {
            return null;
        }

        $access = $request->attributes->get('apiAccess');

        if (! $access instanceof ApiAccessData || $access->apiKey === null) {
            return null;
        }

        return $this->resolveRules($request, $collection, $action)['item_filter'] ?? null;
    }

    /** @param array<string, mixed> $filter */
    public function assertCurrentItemMatchesFilter(Collection $collection, CollectionItem $item, array $filter): void
    {
        $query = $item->newQuery()->withTrashed()->whereKey($item->id)->where('collection_id', $collection->id);
        $this->applyResolvedItemFilter($query, $collection, $filter);
        abort_unless($query->exists(), 403, __('This item is outside your permission filter.'));
    }

    /**
     * @param  array<string, mixed>  $filter
     * @param  array<string, mixed>  $normalizedValues
     */
    public function assertProposedItemMatchesFilter(Collection $collection, array $filter, array $normalizedValues): void
    {
        $rules = ['fields' => [], 'item_filter' => $filter];
        abort_unless(
            $this->rulesService->isMatchingMergedItem($rules, $collection, $normalizedValues, $this->locales->resolve()),
            403,
            __('This item is outside your permission filter.'),
        );
    }

    public function assertItemWritable(
        Request $request,
        Collection $collection,
        CollectionItem $item,
        CollectionPermissionActionEnum $action = CollectionPermissionActionEnum::Update,
    ): void {
        $denialMessage = $this->itemWriteDenialMessage($request, $collection, $item, $action);
        if ($denialMessage !== null) {
            abort_if($this->isItemHidden($request, $collection, $item), 404, __('Item not found.'));
            abort(403, $denialMessage);
        }
    }

    /** Whether a refused write must answer like an item that does not exist, because the actor cannot read the item either. */
    public function isItemHidden(Request $request, Collection $collection, CollectionItem $item): bool
    {
        return ! $this->isItemReadable($request, $collection, $item);
    }

    /**
     * Soft write check behind {@see assertItemWritable()}: the 403 message, or null when the item is writable.
     *
     * ACL-scoped actors without rules for the collection fail closed; everyone else must keep
     * the item inside their item_filter.
     */
    public function itemWriteDenialMessage(
        Request $request,
        Collection $collection,
        CollectionItem $item,
        CollectionPermissionActionEnum $action = CollectionPermissionActionEnum::Update,
    ): ?string {
        $rules = $this->resolveRules($request, $collection, $action);
        if ($rules === null) {
            return $this->isAclScopedActor($request)
                ? __('This action is unauthorized for the collection.')
                : null;
        }

        if ($rules['item_filter'] === null) {
            return null;
        }

        $query = $item->newQuery()->withTrashed()->whereKey($item->id)->where('collection_id', $collection->id);
        $this->applyResolvedItemFilter($query, $collection, $rules['item_filter']);
        if (! $query->exists()) {
            return __('This item is outside your permission filter.');
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function assertWritableFields(Request $request, Collection $collection, array $data, string $operation): void
    {
        $rules = $this->resolveRules($request, $collection, CollectionPermissionActionEnum::from($operation));
        if ($rules === null) {
            $this->abortIfAclScopedWithoutRules($request);

            return;
        }

        $denied = $this->rulesService->deniedWriteFields($rules, $data, $operation);
        if ($denied === []) {
            return;
        }

        throw ValidationException::withMessages([
            'data' => [__('You cannot write fields: :fields', ['fields' => implode(', ', $denied)])],
        ]);
    }

    /**
     * Apply item_filter as SQL constraints before paginate/count.
     *
     * @param  Builder<CollectionItem>  $query
     */
    public function applyItemFilterToQuery(Request $request, Collection $collection, Builder $query, ?string $locale = null): void
    {
        if ($this->readPerimeter->isEnabled()) {
            $this->readPerimeter->constrainItems($query, $collection, $locale);
        }

        $rules = $this->resolveRules($request, $collection);
        if ($rules === null) {
            $this->abortIfAclScopedWithoutRules($request);

            return;
        }

        $this->applyResolvedItemFilter($query, $collection, $rules['item_filter'], $locale);
    }

    /**
     * @param  Builder<CollectionItem>  $query
     * @param  array<string, mixed>|null  $itemFilter
     */
    private function applyResolvedItemFilter(Builder $query, Collection $collection, ?array $itemFilter, ?string $locale = null): void
    {
        if ($itemFilter !== null) {
            $this->itemQueryService->applyPermissionItemFilter($query, $collection, $itemFilter, $locale ?? $this->locales->resolve());
        }
    }

    /**
     * Collection action for an admin user: matching role grant, or Spatie-only unrestricted.
     */
    private function userAllowsCollectionAction(
        User $user,
        Collection $collection,
        CollectionPermissionActionEnum $action,
    ): bool {
        $resolver = app(EffectivePermissionResolverService::class);

        if ($resolver->isSuperAdmin($user)) {
            return true;
        }

        foreach ($resolver->effectiveRoleIds($user) as $roleId) {
            if ($this->guard->allows($roleId, (int) $collection->id, $action)) {
                return true;
            }
        }

        // Spatie-only (no collection_permissions on any role): middleware already gated
        // can-show / can-edit — keep unrestricted collection access.
        if (! $this->userHasAnyCollectionGrant($user)) {
            return match ($action) {
                CollectionPermissionActionEnum::Read => $resolver->hasPermission(
                    $user,
                    PermissionEnum::CanShowCollections->value,
                ),
                default => $resolver->hasPermission(
                    $user,
                    PermissionEnum::CanEditCollections->value,
                ),
            };
        }

        return false;
    }

    /**
     * Null rules mean "no grant for this collection". Fail closed for ACL-scoped actors
     * (API role, or admin user who has at least one collection_permissions grant).
     */
    private function abortIfAclScopedWithoutRules(Request $request): void
    {
        if ($this->isAclScopedActor($request)) {
            abort(403, __('This action is unauthorized for the collection.'));
        }
    }

    /**
     * API role actors, and admin users holding at least one collection_permissions grant.
     */
    private function isAclScopedActor(Request $request): bool
    {
        if ($request->attributes->get('apiAccess') instanceof ApiAccessData) {
            return true;
        }

        $user = $request->user();

        return $user instanceof User && $this->userHasAnyCollectionGrant($user);
    }

    private function userHasAnyCollectionGrant(User $user): bool
    {
        $resolver = app(EffectivePermissionResolverService::class);
        foreach ($resolver->effectiveRoleIds($user) as $roleId) {
            if ($this->guard->matrixForRole($roleId) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Field ACL ∩ item_filter: empty fields map = unrestricted.
     *
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $a
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $b
     * @return array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}
     */
    private function intersectNormalizedRules(array $a, array $b): array
    {
        $fieldsA = $a['fields'];
        $fieldsB = $b['fields'];

        if ($fieldsA === [] && $fieldsB === []) {
            $fields = [];
        } elseif ($fieldsA === []) {
            $fields = $fieldsB;
        } elseif ($fieldsB === []) {
            $fields = $fieldsA;
        } else {
            $fields = [];
            foreach (array_unique([...array_keys($fieldsA), ...array_keys($fieldsB)]) as $name) {
                $fa = $fieldsA[$name] ?? ['read' => false, 'create' => false, 'update' => false];
                $fb = $fieldsB[$name] ?? ['read' => false, 'create' => false, 'update' => false];
                $fields[$name] = [
                    'read' => $fa['read'] && $fb['read'],
                    'create' => $fa['create'] && $fb['create'],
                    'update' => $fa['update'] && $fb['update'],
                ];
            }
        }

        $keyFilter = $a['item_filter'];
        $ownerFilter = $b['item_filter'];

        // Keep the filters separate so an owner's OR across roles stays grouped.
        $itemFilter = $keyFilter !== null && $ownerFilter !== null && $keyFilter !== $ownerFilter
            ? ['_and' => [$keyFilter, $ownerFilter]]
            : ($keyFilter ?? $ownerFilter);

        return [
            'fields' => $fields,
            'item_filter' => $itemFilter,
        ];
    }
}
