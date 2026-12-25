<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Auth\OidcBreakGlassContinuityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Qiick\Access\SuperAdminGuard;

/**
 * Keeps the super-admin role out of reach of delegated administrators.
 *
 * `can-edit-users` / `can-edit-groups` holders may manage ordinary accounts, but
 * granting super-admin (directly or through a group), or editing / deleting an
 * existing super-admin, requires the acting user to be a super-admin. Without
 * this guard any user manager could promote themselves past `Gate::before`.
 */
class SuperAdminGuardService
{
    public function __construct(private EffectivePermissionResolverService $permissionResolver) {}

    /**
     * Every account, role and group change that can cost a super-admin runs through here. In SSO-only
     * mode it must also leave a break-glass account. That is checked again under the locks of this
     * transaction: two requests can each have seen the other's account as the one that remains.
     *
     * @param  callable(): mixed  $change
     */
    public function preserveActiveSuperAdmin(callable $change, string $errorField = 'is_active'): void
    {
        $change = fn () => app(OidcBreakGlassContinuityService::class)->preserveBreakGlassAccount($change, $errorField);

        if (app(SuperAdminGuard::class)->wouldLeaveNoActiveSuperAdmin($change)) {
            throw ValidationException::withMessages([$errorField => __('Keep at least one active super-admin.')]);
        }
    }

    /**
     * Whether the actor may grant, revoke, or manage super-admin access.
     */
    public function canManageSuperAdmins(?User $actor): bool
    {
        return $actor !== null && $this->permissionResolver->isSuperAdmin($actor);
    }

    /**
     * Whether the actor is blocked from editing or deleting the target account. The package reads
     * the role assignment, so a deactivated or deleted super-admin stays protected.
     */
    public function isProtectedFrom(?User $actor, User $target): bool
    {
        return ! $this->canManageSuperAdmins($actor) && app(SuperAdminGuard::class)->isProtectedFrom($actor, $target);
    }

    /**
     * Whether any of the given role ids is the super-admin role.
     *
     * @param  array<int, mixed>  $roleIds
     */
    public function hasSuperAdminRole(array $roleIds): bool
    {
        return Role::query()
            ->whereIn('id', $this->integerIds($roleIds))
            ->where('name', RoleEnum::SuperAdmin->value)
            ->exists();
    }

    /**
     * Whether any of the given role names is the super-admin role.
     *
     * @param  array<int, string>  $roleNames
     */
    public function hasSuperAdminRoleName(array $roleNames): bool
    {
        return in_array(RoleEnum::SuperAdmin->value, $roleNames, true);
    }

    /**
     * Whether any of the given groups (including soft-deleted ones) grants the super-admin role to its members.
     *
     * @param  array<int, mixed>  $groupIds
     */
    public function hasSuperAdminGroup(array $groupIds): bool
    {
        return UserGroup::withTrashed()
            ->whereIn('id', $this->integerIds($groupIds))
            ->whereHas('roles', fn (Builder $roleQuery) => $roleQuery->where('name', RoleEnum::SuperAdmin->value))
            ->exists();
    }

    /**
     * Whether any of the given users (including soft-deleted ones) is a super-admin, directly or via a group.
     *
     * @param  array<int, mixed>  $userIds
     */
    public function hasSuperAdminUser(array $userIds): bool
    {
        $isSuperAdminRole = fn (Builder $roleQuery) => $roleQuery->where('name', RoleEnum::SuperAdmin->value);

        return User::withTrashed()
            ->whereIn('id', $this->integerIds($userIds))
            ->where(fn (Builder $userQuery) => $userQuery
                ->whereHas('roles', $isSuperAdminRole)
                ->orWhereHas('groups.roles', $isSuperAdminRole))
            ->exists();
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private function integerIds(array $ids): array
    {
        return array_values(array_map('intval', array_filter($ids, 'is_numeric')));
    }
}
