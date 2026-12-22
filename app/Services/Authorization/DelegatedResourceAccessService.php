<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\FilePermission;
use App\Models\User;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Api\CollectionPermissionRulesService;

/** Compare the browser ACLs and credential role grants against a delegating user's ceiling. */
final readonly class DelegatedResourceAccessService
{
    public function __construct(
        private EffectivePermissionResolverService $permissions,
        private CollectionPermissionGuardService $collections,
        private CollectionPermissionRulesService $rules,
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

            $authority = $this->collections->rulesForUser($actor, $collectionId);
            $proposed = $target !== null
                ? $this->collections->rulesForUser($target, $collectionId)
                : $this->rules->merge(array_values(array_filter(
                    array_map(fn (int $roleId): ?array => $this->collections->rulesFor($roleId, $collectionId), $roleIds),
                )));

            if ($authority === null || $proposed === null || ! $this->coversRules($authority, $proposed)) {
                return false;
            }

            foreach ($actions as $action => $isAllowed) {
                if ($isAllowed && ! $this->allowsCollectionAction($actor, $actorMatrix, $collectionId, $action)) {
                    return false;
                }
            }
        }

        return array_diff($this->fileActions($roleIds), $this->fileActions($actorRoleIds)) === [];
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
                $authority = $this->collections->rulesForUser($actor, (int) $collectionId);
                $rules = $this->rules->normalize(is_array($proposed['rules'] ?? null) ? $proposed['rules'] : null);
                if ($collection === null || ! $this->organisations->canAccess($actor, $collection->organisation_id)
                    || ! $this->allowsCollectionAction($actor, $actorMatrix, (int) $collectionId, $action)
                    || $authority === null || ! $this->coversRules($authority, $rules)) {
                    return false;
                }
            }
        }

        return $hasGrant || $actorMatrix === [] || ! $this->hasCoarseCollectionAccess($permissionNames);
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
