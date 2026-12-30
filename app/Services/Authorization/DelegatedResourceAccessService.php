<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Data\EffectiveDelegatedAccessData;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\FilePermission;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Api\CollectionPermissionRulesService;
use App\Services\Api\CollectionPermissionSourceService;
use App\Services\Api\CollectionPermissionSyncService;
use App\Services\Api\FilePermissionSyncService;

/**
 * Compare the browser ACLs and credential role grants against a delegating user's ceiling.
 *
 * @phpstan-import-type CollectionRules from EffectiveDelegatedAccessData
 */
final readonly class DelegatedResourceAccessService
{
    public function __construct(
        private EffectivePermissionResolverService $permissions,
        private CollectionPermissionGuardService $collections,
        private CollectionPermissionRulesService $rules,
        private CollectionPermissionSourceService $source,
        private OrganisationScopeService $organisations,
    ) {}

    /**
     * @param  list<int>  $roleIds
     * @param  list<string>  $rolePermissions  Used when comparing a role without a specific assignee.
     */
    public function canGrant(User $actor, array $roleIds, ?User $target = null, array $rolePermissions = []): bool
    {
        $actorRoleIds = $this->permissions->effectiveRoleIds($actor);
        $actorMatrix = $this->collectionMatrix($actorRoleIds);
        $targetMatrix = $this->collectionMatrix($roleIds);

        $targetPermissions = $target === null ? $rolePermissions : $this->permissions->permissionsFor($target);
        if ($targetMatrix === [] && $actorMatrix !== [] && $this->hasCoarseCollectionAccess($targetPermissions)) {
            // A Spatie-only account can use its collection abilities across the organisation.
            return false;
        }

        $collectionOrganisations = Collection::query()->whereKey(array_keys($targetMatrix))->pluck('organisation_id', 'id');
        foreach ($targetMatrix as $collectionId => $actions) {
            if (! $collectionOrganisations->has($collectionId)
                || ! $this->organisations->canAccess($actor, $collectionOrganisations->get($collectionId))) {
                return false;
            }

            foreach (array_keys(array_filter($actions)) as $action) {
                // Per action: broad update rules are no authority to grant broad reading.
                $grantedAction = CollectionPermissionActionEnum::from($action);
                $authority = $this->collections->rulesForUser($actor, $collectionId, $grantedAction);
                $proposed = $target !== null
                    ? $this->collections->rulesForUser($target, $collectionId, $grantedAction)
                    : $this->rules->merge(array_values(array_filter(
                        array_map(fn (int $roleId): ?array => $this->collections->rulesFor($roleId, $collectionId, $grantedAction), $roleIds),
                    )));

                if ($authority === null || $proposed === null || ! $this->coversRules($authority, $proposed)
                    || ! $this->allowsCollectionAction($actor, $actorMatrix, $collectionId, $action)) {
                    return false;
                }
            }
        }

        return array_diff($this->fileActions($roleIds), $this->fileActions($actorRoleIds)) === [];
    }

    /**
     * A role with no explicit ACL can enable the legacy organisation-wide collection fallback.
     *
     * @param  list<string>  $newPermissions
     */
    public function canAddPermissionsToRole(User $actor, ?Role $role, array $newPermissions): bool
    {
        return $this->permissions->isSuperAdmin($actor)
            || ! $this->hasCoarseCollectionAccess($newPermissions)
            || ($role !== null && $this->source->bundleForRole((int) $role->id)['matrix'] !== [])
            || $this->collectionMatrix($this->permissions->effectiveRoleIds($actor)) === [];
    }

    /**
     * Read uncommitted grant changes directly without publishing them to the shared ACL cache.
     * A deactivated account is read by its assignments, so grants to it stay within the ceiling
     * and reactivating it is not a gain.
     */
    public function snapshot(User $account): EffectiveDelegatedAccessData
    {
        $organisation = $this->organisations->organisation($account);

        return $this->organisations->runInOrganisation($organisation, fn (): EffectiveDelegatedAccessData => $this->permissions->withAssignedAccess($account, function (User $user) use ($organisation): EffectiveDelegatedAccessData {
            $permissions = $this->permissions->permissionsFor($user);
            $roleIds = $this->permissions->effectiveRoleIds($user);
            $actions = [];
            $rules = [];
            foreach ($roleIds as $roleId) {
                $bundle = $this->source->bundleForRole($roleId);
                foreach ($bundle['matrix'] as $collectionId => $roleActions) {
                    $actions[$collectionId] = ($actions[$collectionId] ?? []) + $roleActions;
                    foreach (array_keys(array_filter($roleActions)) as $action) {
                        $rules[$collectionId][$action][] = $this->rules->forAction(
                            $this->rules->normalize($bundle['rules'][$collectionId] ?? null),
                            CollectionPermissionActionEnum::from($action),
                        );
                    }
                }
            }

            $mergedRules = [];
            foreach ($rules as $collectionId => $setsByAction) {
                foreach ($setsByAction as $action => $sets) {
                    $mergedRules[$collectionId][$action] = $this->rules->merge($sets) ?? $this->rules->normalize(null);
                }
            }

            return new EffectiveDelegatedAccessData(
                $organisation,
                $this->permissions->isSuperAdmin($user),
                $permissions,
                $actions === [] ? $this->unscopedActions($permissions) : [],
                $actions,
                $mergedRules,
                $this->fileActions($roleIds),
            );
        }));
    }

    /**
     * Existing access can be retained. Any gain needs a witness in the actor's original authority.
     * Each collection action uses one witness for both its field and item rules.
     */
    public function canChangeAccess(
        ?EffectiveDelegatedAccessData $before,
        EffectiveDelegatedAccessData $after,
        ?EffectiveDelegatedAccessData $actor,
    ): bool {
        if ($actor?->isSuperAdmin === true || $before?->isSuperAdmin === true) {
            return true;
        }

        $authority = $after->organisation === $actor?->organisation ? $actor : null;
        if ($after->isSuperAdmin
            || array_diff($after->permissions, $before->permissions ?? [], $authority->permissions ?? []) !== []
            || array_diff($after->fileActions, $before->fileActions ?? [], $authority->fileActions ?? []) !== []) {
            return false;
        }

        foreach ($after->unscopedActions as $action) {
            if (! $this->coversCollection($before, $after, null, $action)
                && ! $this->coversCollection($authority, $after, null, $action)) {
                return false;
            }
        }

        foreach ($after->collectionActions as $collectionId => $actions) {
            foreach (array_keys($actions) as $action) {
                if (! $this->coversCollection($before, $after, $collectionId, $action)
                    && ! $this->coversCollection($authority, $after, $collectionId, $action)) {
                    return false;
                }
            }
        }

        return true;
    }

    private function coversCollection(
        ?EffectiveDelegatedAccessData $access,
        EffectiveDelegatedAccessData $after,
        ?int $collectionId,
        string $action,
    ): bool {
        if ($access === null) {
            return false;
        }

        $browserPermission = match (CollectionPermissionActionEnum::tryFrom($action)) {
            CollectionPermissionActionEnum::Read => PermissionEnum::CanShowCollections,
            CollectionPermissionActionEnum::Create => PermissionEnum::CanCreateCollections,
            CollectionPermissionActionEnum::Update => PermissionEnum::CanEditCollections,
            CollectionPermissionActionEnum::Delete => PermissionEnum::CanDeleteCollections,
            null => null,
        };
        // An existing grant is not a witness for browser access it did not previously enable.
        if ($browserPermission !== null && in_array($browserPermission->value, $after->permissions, true)
            && ! in_array($browserPermission->value, $access->permissions, true)) {
            return false;
        }

        return in_array($action, $access->unscopedActions, true)
            || ($collectionId !== null && ($access->collectionActions[$collectionId][$action] ?? false)
                && $this->coversRules($access->collectionRules[$collectionId][$action], $after->collectionRules[$collectionId][$action]));
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    private function unscopedActions(array $permissions): array
    {
        return array_values(array_filter(CollectionPermissionActionEnum::values(), fn (string $action): bool => in_array(
            $action === CollectionPermissionActionEnum::Read->value ? PermissionEnum::CanShowCollections->value : PermissionEnum::CanEditCollections->value,
            $permissions,
            true,
        )));
    }

    /**
     * Check submitted role ACLs before they are saved. Clearing all ACLs can restore the
     * project's legacy, organisation-wide access for a role with collection permissions.
     *
     * @param  array<array-key, mixed>  $grants
     * @param  list<string>  $permissionNames
     */
    public function canSetCollectionGrants(User $actor, array $grants, array $permissionNames): bool
    {
        $actorMatrix = $this->collectionMatrix($this->permissions->effectiveRoleIds($actor));
        $hasGrant = false;

        foreach ($grants as $collectionId => $proposed) {
            if ((! is_int($collectionId) && ! ctype_digit($collectionId)) || ! is_array($proposed)) {
                return false;
            }

            foreach (CollectionPermissionActionEnum::values() as $action) {
                if (! ($proposed[$action] ?? false)) {
                    continue;
                }

                $hasGrant = true;
                $collection = Collection::query()->find((int) $collectionId);
                $grantedAction = CollectionPermissionActionEnum::from($action);
                $authority = $this->collections->rulesForUser($actor, (int) $collectionId, $grantedAction);
                $rules = $this->rules->forAction($this->rules->normalize(is_array($proposed['rules'] ?? null) ? $proposed['rules'] : null), $grantedAction);
                if ($collection === null || ! $this->organisations->canAccess($actor, $collection->organisation_id)
                    || ! $this->allowsCollectionAction($actor, $actorMatrix, (int) $collectionId, $action)
                    || $authority === null || ! $this->coversRules($authority, $rules)) {
                    return false;
                }
            }
        }

        return $hasGrant || $actorMatrix === [] || ! $this->hasCoarseCollectionAccess($permissionNames);
    }

    /**
     * Saving a role replaces its grants, so a grant the submitted ones change or leave out must be
     * within the actor's own access.
     *
     * @param  array<array-key, mixed>  $submitted
     */
    public function canReplaceCollectionGrants(User $actor, Role $role, array $submitted): bool
    {
        $actions = CollectionPermissionActionEnum::values();
        $comparable = fn (mixed $entry): array => [
            array_map(fn (string $action): bool => is_array($entry) && filter_var($entry[$action] ?? false, FILTER_VALIDATE_BOOLEAN), $actions),
            $this->rules->normalize(is_array($entry) && is_array($entry['rules'] ?? null) ? $entry['rules'] : null),
        ];
        $changed = array_filter(
            app(CollectionPermissionSyncService::class)->matrixForRole($role),
            fn (array $current, int $collectionId): bool => $comparable($current) != $comparable($submitted[$collectionId] ?? null),
            ARRAY_FILTER_USE_BOTH,
        );

        return $this->canSetCollectionGrants($actor, $changed, []);
    }

    /** @param array<array-key, mixed> $submitted */
    public function canReplaceFileGrants(User $actor, Role $role, array $submitted): bool
    {
        $removed = array_filter(
            app(FilePermissionSyncService::class)->grantsForRole($role),
            fn (bool $isGranted, string $action): bool => $isGranted && ! filter_var($submitted[$action] ?? false, FILTER_VALIDATE_BOOLEAN),
            ARRAY_FILTER_USE_BOTH,
        );

        return $this->canSetFileGrants($actor, $removed);
    }

    /** @param array<array-key, mixed> $grants */
    public function canSetFileGrants(User $actor, array $grants): bool
    {
        $actions = array_values(array_filter(FilePermissionActionEnum::values(), fn (string $action): bool => (bool) ($grants[$action] ?? false)));

        return array_diff($actions, $this->fileActions($this->permissions->effectiveRoleIds($actor))) === [];
    }

    /** @param list<string> $permissionNames */
    private function hasCoarseCollectionAccess(array $permissionNames): bool
    {
        return array_intersect($permissionNames, [
            PermissionEnum::CanShowCollections->value,
            PermissionEnum::CanEditCollections->value,
        ]) !== [];
    }

    /**
     * @param  list<int>  $roleIds
     * @return array<int, array<string, bool>>
     */
    private function collectionMatrix(array $roleIds): array
    {
        $matrix = [];
        foreach ($roleIds as $roleId) {
            foreach ($this->collections->matrixForRole($roleId) as $collectionId => $actions) {
                $matrix[$collectionId] = ($matrix[$collectionId] ?? []) + $actions;
            }
        }

        return $matrix;
    }

    /** @param array<int, array<string, bool>> $actorMatrix */
    private function allowsCollectionAction(User $actor, array $actorMatrix, int $collectionId, string $action): bool
    {
        if ($actorMatrix === []) {
            $permission = $action === CollectionPermissionActionEnum::Read->value
                ? PermissionEnum::CanShowCollections : PermissionEnum::CanEditCollections;

            return $this->permissions->hasPermission($actor, $permission->value);
        }

        return $actorMatrix[$collectionId][$action] ?? false;
    }

    /**
     * A filter whose containment cannot be established is not delegable.
     *
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $authority
     * @param  array{fields: array<string, array{read: bool, create: bool, update: bool}>, item_filter: array<string, mixed>|null}  $proposed
     */
    private function coversRules(array $authority, array $proposed): bool
    {
        if ($authority['item_filter'] !== null && $authority['item_filter'] !== $proposed['item_filter']) {
            return false;
        }

        if ($authority['fields'] !== [] && $proposed['fields'] === []) {
            return false;
        }

        foreach ($proposed['fields'] as $name => $operations) {
            foreach ($operations as $operation => $isAllowed) {
                if ($isAllowed && ! $this->rules->isFieldAllowed($authority, $name, $operation)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @param  list<int>  $roleIds
     * @return list<string>
     */
    private function fileActions(array $roleIds): array
    {
        $actions = FilePermission::query()->whereIn('role_id', $roleIds)->where('allowed', true)
            ->get(['action'])->map(fn (FilePermission $grant): string => $grant->action instanceof FilePermissionActionEnum
                ? $grant->action->value : (string) $grant->action)->unique()->all();

        return array_values($actions);
    }
}
