<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\EffectivePermissionResolver as AccessPermissionResolver;
use Spatie\Permission\Models\Permission;

/**
 * Resolves effective permissions and roles from direct assignment and group inheritance.
 */
class EffectivePermissionResolverService
{
    public function __construct(
        private readonly AccessPermissionResolver $access,
        private readonly LegacyPermissionCacheService $legacyCache,
    ) {}

    /**
     * Flat list of permission names effective for the user.
     *
     * @return list<string>
     */
    public function permissionsFor(User $user): array
    {
        if ($this->legacyCache->hasAccessGroupSchema()) {
            return $this->access->permissionsFor($user);
        }

        return $this->resolve($user)['permissions'];
    }

    /**
     * Whether the user has the given permission; super-admin always passes.
     */
    public function hasPermission(User $user, string $permission): bool
    {
        if ($this->legacyCache->hasAccessGroupSchema()) {
            return $this->access->hasPermission($user, $permission);
        }

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        return in_array($permission, $this->permissionsFor($user), true);
    }

    /**
     * @return list<string>
     */
    public function roleNamesFor(User $user): array
    {
        if ($this->legacyCache->hasAccessGroupSchema()) {
            return $this->access->roleNamesFor($user);
        }

        return $this->resolve($user)['role_names'];
    }

    /**
     * Role ids from direct assignment ∪ roles attached via the user's groups.
     *
     * @return list<int>
     */
    public function effectiveRoleIds(User $user): array
    {
        if ($this->legacyCache->hasAccessGroupSchema()) {
            return array_map(intval(...), $this->access->effectiveRoleIds($user));
        }

        return $this->resolve($user)['role_ids'];
    }

    /** @param array<int> $roleIds */
    public function canGrantRoles(?User $actor, array $roleIds): bool
    {
        if ($actor === null) {
            return false;
        }

        $credential = app(RequestActorResolverService::class)->apiAccess();
        if ($credential !== null && array_diff($roleIds, [$credential->roleId()]) !== []) {
            return false;
        }

        if ($roleIds === [] || ($credential === null && $this->isSuperAdmin($actor))) {
            return true;
        }

        $roles = Role::query()->whereKey($roleIds)->with('permissions')->get();
        if ($roles->count() !== count(array_unique($roleIds)) || $roles->contains('name', RoleEnum::SuperAdmin->value)) {
            return false;
        }

        $resources = app(DelegatedResourceAccessService::class);

        return $roles->every(function (Role $role) use ($actor, $resources): bool {
            $permissionNames = array_values($role->permissions->pluck('name')->map(strval(...))->all());

            return $this->canGrantPermissions($actor, $permissionNames)
                && $resources->canGrant($actor, [(int) $role->id], rolePermissions: $permissionNames);
        });
    }

    /** Credential changes and restores must stay within the caller's full effective authority. */
    public function canGrantAccountAccess(?User $actor, User $target): bool
    {
        if ($actor === null) {
            return false;
        }

        if (app(RequestActorResolverService::class)->apiAccess() === null && $this->isSuperAdmin($actor)) {
            return true;
        }

        return $this->withAssignedAccess($target, function (User $account) use ($actor): bool {
            $permissions = $this->permissionsFor($account);
            $roleIds = $this->effectiveRoleIds($account);
            $resources = app(DelegatedResourceAccessService::class);
            if (! $this->canGrantPermissions($actor, $permissions) || ! $resources->canGrant($actor, $roleIds, $account)) {
                return false;
            }

            $archivedRoles = $this->archivedGroupRoles($account);
            if ($archivedRoles->isEmpty()) {
                return true;
            }

            if ($archivedRoles->contains('name', RoleEnum::SuperAdmin->value)) {
                return false;
            }

            // An archived group can restore its grants without a new account assignment.
            $archivedPermissionNames = $archivedRoles->flatMap(
                fn (Role $role): array => array_values(array_map(strval(...), $role->permissions->pluck('name')->all())),
            )->all();
            $projectedPermissions = [...$permissions, ...array_values($archivedPermissionNames)];
            $projectedRoleIds = [...$roleIds, ...array_map(intval(...), $archivedRoles->modelKeys())];

            return $this->canGrantPermissions($actor, $projectedPermissions)
                && $resources->canGrant($actor, $projectedRoleIds, rolePermissions: $projectedPermissions);
        });
    }

    /** @return Collection<int, Role> */
    private function archivedGroupRoles(User $account): Collection
    {
        $groupRoles = $account->groups()->getQuery()
            ->onlyTrashed()
            ->join('user_group_role', 'user_group_role.user_group_id', '=', 'user_groups.id')
            ->select('user_group_role.role_id');
        $this->restrictExpiredMemberships($groupRoles->getQuery());

        $roles = Role::query()->with('permissions');
        if ($this->legacyCache->hasAccessGroupSchema()) {
            $teamId = app(TeamContextContract::class)->currentId();
            $groupRoles->where(fn ($boundary) => $boundary
                ->whereNull('user_groups.organisation_id')->orWhere('user_groups.organisation_id', $teamId));
            if (config()->boolean('permission.teams')) {
                $groupRoles->where(fn ($boundary) => $boundary
                    ->whereNull('roles.organisation_id')->orWhereColumn('roles.organisation_id', 'user_groups.organisation_id'));
            }
        }

        return $roles->whereIn('roles.id', $groupRoles)->get();
    }

    /**
     * Read what an account's assignments give it, even while it is deactivated or deleted.
     *
     * An inactive account has no effective permissions, but whoever manages it must hold what it
     * regains on reactivation. The callback receives a copy, so the caller's loaded relations stay.
     *
     * @template TResult
     *
     * @param  Closure(User): TResult  $read
     * @return TResult
     */
    public function withAssignedAccess(User $account, Closure $read): mixed
    {
        $subject = $account->withoutRelations();
        $this->access->forget($subject);

        try {
            return app(AccessActiveUsersService::class)->disregardingActivityOf($subject, fn (): mixed => $read($subject));
        } finally {
            $this->access->forget($subject);
        }
    }

    /** @param array<string> $permissionNames */
    public function canGrantPermissions(?User $actor, array $permissionNames): bool
    {
        $credential = app(RequestActorResolverService::class)->apiAccess();
        if ($credential !== null && array_diff($permissionNames, $credential->role->permissions()->pluck('name')->all()) !== []) {
            return false;
        }

        return $actor !== null && ($this->isSuperAdmin($actor)
            || array_diff($permissionNames, $this->permissionsFor($actor)) === []);
    }

    /**
     * Whether the user may give a credential this scope: an API key they issue or an OAuth grant
     * they approve never holds more than they do ({@see ApiKeyScopeEnum::requiredCreatorPermissions()}).
     * The one rule both doors use, so a scope refused on the key form is refused on the consent
     * screen too.
     */
    public function canGrantScope(User $user, ApiKeyScopeEnum $scope): bool
    {
        foreach ($scope->requiredCreatorPermissions() as $requiredPermission) {
            if (! $this->hasPermission($user, $requiredPermission->value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the user holds the super-admin role via direct or group roles.
     */
    public function isSuperAdmin(User $user): bool
    {
        if ($this->legacyCache->hasAccessGroupSchema()) {
            return $this->access->isSuperAdmin($user);
        }

        return in_array(RoleEnum::SuperAdmin->value, $this->roleNamesFor($user), true);
    }

    /**
     * Clear cached resolution for one user or the entire cache.
     */
    public function forget(?User $user = null): void
    {
        $this->access->forget($user);

        if ($user === null) {
            $this->legacyCache->forget();
        } elseif ($user->exists) {
            $this->legacyCache->forget($user->id);
        }
    }

    /**
     * @return array{permissions: list<string>, role_names: list<string>, role_ids: list<int>}
     */
    private function resolve(User $user): array
    {
        $cached = $this->legacyCache->forUser($user->id);

        if ($cached !== null) {
            return $cached;
        }

        $directRoles = $user->roles()->select('roles.id', 'roles.name')->get();
        $groups = $user->groups();
        $this->restrictExpiredMemberships($groups->getQuery()->getQuery());

        $groupRoles = $groups->with('roles:id,name')
            ->get()
            ->flatMap(fn ($group) => $group->roles);

        $mergedRoles = $directRoles
            ->concat($groupRoles)
            ->unique('id')
            ->values();

        $roleNames = $mergedRoles
            ->pluck('name')
            ->filter(static fn (mixed $name): bool => is_string($name))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $roleIds = $mergedRoles
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        if (in_array(RoleEnum::SuperAdmin->value, $roleNames, true)) {
            $permissions = PermissionEnum::values();
        } else {
            // Spatie reads both relations; load them once (strict models forbid lazy loads).
            $user->loadMissing(['permissions', 'roles.permissions']);
            $directPermissionNames = $user->getAllPermissions()->pluck('name');

            $groupPermissionNames = Permission::query()
                ->whereHas('roles', function ($query) use ($user): void {
                    $query->whereIn('roles.id', function ($subQuery) use ($user): void {
                        $subQuery->select('user_group_role.role_id')
                            ->from('user_group_role')
                            ->join('user_group_user', 'user_group_user.user_group_id', '=', 'user_group_role.user_group_id')
                            ->join('user_groups', 'user_groups.id', '=', 'user_group_user.user_group_id')
                            ->whereNull('user_groups.deleted_at')
                            ->where('user_group_user.user_id', $user->id);
                        $this->restrictExpiredMemberships($subQuery);
                    });
                })
                ->pluck('name');

            $permissions = $directPermissionNames
                ->merge($groupPermissionNames)
                ->filter(static fn (mixed $name): bool => is_string($name))
                ->unique()
                ->sort()
                ->values()
                ->all();
        }

        return $this->legacyCache->put($user->id, [
            'permissions' => array_values($permissions),
            'role_names' => array_values($roleNames),
            'role_ids' => array_values($roleIds),
        ]);
    }

    /** The preflight can also run before the expansion migration. */
    private function restrictExpiredMemberships(Builder $memberships): void
    {
        if ($this->legacyCache->hasMembershipExpiry()) {
            $memberships->where(function (Builder $window): void {
                $window->whereNull('user_group_user.expires_at')
                    ->orWhere('user_group_user.expires_at', '>', Date::now('UTC'));
            });
        }
    }
}
