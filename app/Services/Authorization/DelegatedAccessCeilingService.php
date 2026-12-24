<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Api\CollectionPermissionRulesService;
use App\Services\Api\FilePermissionGuardService;
use Illuminate\Database\Eloquent\Collection;

/** Compare proposed 1.5 role assignments against the administrator's current authority. */
final readonly class DelegatedAccessCeilingService
{
    public function __construct(
        private EffectivePermissionResolverService $permissions,
        private CollectionPermissionGuardService $collections,
        private CollectionPermissionRulesService $rules,
        private FilePermissionGuardService $files,
    ) {}

    public function isInstanceAdmin(User $actor): bool
    {
        return $this->permissions->isSuperAdmin($actor);
    }

    public function allowsUser(User $actor, User $target): bool
    {
        if ($this->isInstanceAdmin($actor)) {
            return true;
        }

        // Restoring an archived group reactivates its existing memberships.
        $roleIds = array_values(array_map(intval(...), $target->roles()->pluck('roles.id')->all()));
        $groupIds = array_values(array_map(intval(...), $target->groups()->withTrashed()->pluck('user_groups.id')->all()));

        return $this->allowsAssignments($actor, $target, $roleIds, $groupIds);
    }

    public function allowsRole(User $actor, int $roleId): bool
    {
        return $this->allowsAssignments($actor, null, [$roleId], []);
    }

    /**
     * Compare the complete projected assignment, including removals and inherited grants.
     *
     * @param  list<int>  $roleIds
     * @param  list<int>  $groupIds
     */
    public function allowsAssignments(User $actor, ?User $target, array $roleIds, array $groupIds): bool
    {
        if ($this->isInstanceAdmin($actor)) {
            return true;
        }

        $groups = UserGroup::withTrashed()->whereIntegerInRaw('id', $groupIds)->with('roles')->get();
        $roles = Role::query()->whereIntegerInRaw('id', $roleIds)
            ->orWhereIntegerInRaw('id', $groups->flatMap(fn (UserGroup $group) => $group->roles->modelKeys())->all())
            ->with('permissions')->get();
        $directPermissions = array_values(array_map(strval(...), $target?->permissions()->pluck('name')->all() ?? []));

        // An existing group membership can grant access again if the group is restored.
        if (! $this->allowsAssignedRoles($actor, $roles, $directPermissions)) {
            return false;
        }

        $activeRoleIds = [...$roleIds, ...$groups->reject->trashed()->flatMap(fn (UserGroup $group) => $group->roles->modelKeys())->all()];

        // Only active roles can constrain the account's current collection access.
        $activeRoles = $roles->whereIn('id', $activeRoleIds);

        return $activeRoles->count() === $roles->count()
            || $this->allowsAssignedRoles($actor, $activeRoles, $directPermissions);
    }

    /**
     * @param  Collection<int, Role>  $roles
     * @param  list<string>  $directPermissions
     */
    private function allowsAssignedRoles(User $actor, Collection $roles, array $directPermissions): bool
    {
        if ($roles->contains('name', RoleEnum::SuperAdmin->value)) {
            return false;
        }

        $permissionNames = $roles->flatMap(fn (Role $role) => $role->permissions->pluck('name'))->all();
        $projectedRoleIds = array_values(array_map('intval', $roles->modelKeys()));

        return $this->allows($actor, [...array_values($permissionNames), ...$directPermissions], $projectedRoleIds);
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<int>  $roleIds
     */
    private function allows(User $actor, array $permissions, array $roleIds): bool
    {
        $actorPermissions = $this->permissions->permissionsFor($actor);
        if (array_diff($permissions, $actorPermissions) !== []) {
            return false;
        }

        $actorRoles = $this->permissions->effectiveRoleIds($actor);
        $actorMatrix = $this->collectionMatrix($actorRoles);
        $matrix = $this->collectionMatrix($roleIds);
        if ($matrix === [] && $actorMatrix !== [] && array_intersect($permissions, [PermissionEnum::CanShowCollections->value, PermissionEnum::CanEditCollections->value]) !== []) {
            return false;
        }

        foreach ($matrix as $collectionId => $actions) {
            foreach (array_keys(array_filter($actions)) as $action) {
                $permission = $action === CollectionPermissionActionEnum::Read->value ? PermissionEnum::CanShowCollections : PermissionEnum::CanEditCollections;
                if ($actorMatrix === [] && in_array($permission->value, $actorPermissions, true)) {
                    continue;
                }

                if (! ($actorMatrix[$collectionId][$action] ?? false) || ! $this->allowsRules($actor, $roleIds, $collectionId, CollectionPermissionActionEnum::from($action))) {
                    return false;
                }
            }
        }

        $actorFiles = $this->fileGrants($actorRoles);

        return array_diff($this->fileGrants($roleIds), $actorFiles) === [];
    }

    /**
     * @param  list<int>  $roles
     * @return array<int, array<string, bool>>
     */
    private function collectionMatrix(array $roles): array
    {
        $matrix = [];
        foreach ($roles as $roleId) {
            foreach ($this->collections->matrixForRole($roleId) as $collection => $actions) {
                $matrix[$collection] ??= [];
                foreach ($actions as $action => $allowed) {
                    $matrix[$collection][$action] = ($matrix[$collection][$action] ?? false) || $allowed;
                }
            }
        }

        return $matrix;
    }

    /** @param list<int> $roleIds */
    private function allowsRules(User $actor, array $roleIds, int $collectionId, CollectionPermissionActionEnum $action): bool
    {
        $authority = $this->collections->rulesForUser($actor, $collectionId, $action);
        $sets = [];
        foreach ($roleIds as $roleId) {
            $rules = $this->collections->rulesFor($roleId, $collectionId, $action);
            if ($rules !== null) {
                $sets[] = $rules;
            }
        }
        $requested = $this->rules->merge($sets);

        // Accept identical restrictions or an unrestricted authority. Unproven filter implications fail closed.
        return $authority === $requested || ($authority !== null && $authority['fields'] === [] && $authority['item_filter'] === null);
    }

    /**
     * @param  list<int>  $roles
     * @return list<string>
     */
    private function fileGrants(array $roles): array
    {
        $actions = [];
        foreach ($roles as $roleId) {
            array_push($actions, ...array_keys(array_filter($this->files->grantsForRole($roleId))));
        }

        return array_values(array_unique($actions));
    }
}
