<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\DelegatedResourceAccessService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Auth\Access\Response;

/**
 * Admin decisions on roles.
 *
 * Each ability requires the same permission as its `permission:` route middleware
 * (super-admins pass through the resolver; a missing permission is a message-less deny).
 * Record abilities keep the super-admin role and locked system roles (`is_system`,
 * `public`) intact, and refuse deleting a role that API keys still reference.
 * These invariants bind super-admins too, so their denials carry the message the
 * admin UI shows.
 */
final class RolePolicy
{
    public function __construct(
        private readonly EffectivePermissionResolverService $permissionResolver,
        private readonly OrganisationScopeService $organisations,
    ) {}

    public function viewAny(?User $user): bool
    {
        return $this->hasPermission($user, PermissionEnum::CanShowRoles);
    }

    public function create(?User $user): bool
    {
        return $this->hasPermission($user, PermissionEnum::CanCreateRoles);
    }

    /**
     * Cloning the super-admin role or a locked system role is refused: a copy would
     * spread its special meaning to an ordinary, editable role.
     */
    public function duplicate(?User $user, Role $role): Response
    {
        if (! $this->hasPermission($user, PermissionEnum::CanCreateRoles)
            || ($role->organisation_id !== null && ! $this->organisations->canAccess($user, $role->organisation_id))) {
            return Response::deny();
        }

        if ($this->isProtected($role)) {
            return Response::deny(__('This role cannot be duplicated.'));
        }

        $permissionNames = array_values($role->permissions()->pluck('name')->map(strval(...))->all());
        if (! $this->permissionResolver->canGrantPermissions($user, $permissionNames)) {
            return Response::deny(__('You can only grant permissions you hold.'));
        }

        if ($user !== null && (! $this->canManageResourceGrants($user, $role)
            || ! app(DelegatedResourceAccessService::class)->canAddPermissionsToRole($user, $role, $permissionNames))) {
            return Response::deny(__('You can only grant resource access you hold.'));
        }

        return Response::allow();
    }

    /**
     * Built-in roles keep their name (the application finds them by it, and grants the admin
     * role new permissions), and locked system roles cannot be renamed. Updates that keep the name (no name, or
     * the same one) stay allowed, so their permissions and matrices remain editable.
     *
     * @param  mixed  $requestedName  The requested new name, or null when the update does not rename.
     */
    public function update(?User $user, Role $role, mixed $requestedName = null): Response
    {
        if (! $this->hasPermission($user, PermissionEnum::CanEditRoles)
            || ($role->organisation_id !== null && ! $this->organisations->canAccess($user, $role->organisation_id))) {
            return Response::deny();
        }

        $isRename = $requestedName !== null && $requestedName !== $role->name;

        if ($role->name === RoleEnum::SuperAdmin->value && $isRename) {
            return Response::deny(__('The super-admin role cannot be renamed.'));
        }

        if ($role->isLockedSystemRole() && $isRename) {
            return Response::deny(__('System roles cannot be renamed.'));
        }

        if ($isRename && RoleEnum::tryFrom($role->name) !== null) {
            return Response::deny(__('Built-in roles cannot be renamed.'));
        }

        return Response::allow();
    }

    public function delete(?User $user, Role $role): Response
    {
        if (! $this->hasPermission($user, PermissionEnum::CanDeleteRoles)
            || ($role->organisation_id !== null && ! $this->organisations->canAccess($user, $role->organisation_id))) {
            return Response::deny();
        }

        if ($this->isProtected($role)) {
            return Response::deny(__('This role cannot be deleted.'));
        }

        if (! $this->permissionResolver->canGrantPermissions($user, array_values($role->permissions()->pluck('name')->map(strval(...))->all()))) {
            return Response::deny(__('You can only remove permissions you hold.'));
        }

        if ($user !== null && ! $this->canManageResourceGrants($user, $role)) {
            return Response::deny(__('You can only grant resource access you hold.'));
        }

        $apiKeyCount = $role->apiKeys()->count();

        if ($apiKeyCount > 0) {
            return Response::deny(trans_choice('This role cannot be deleted while :count API key still uses it.|This role cannot be deleted while :count API keys still use it.', $apiKeyCount, [
                'count' => $apiKeyCount,
            ]));
        }

        return Response::allow();
    }

    private function hasPermission(?User $user, PermissionEnum $permission): bool
    {
        return $user !== null && $this->permissionResolver->hasPermission($user, $permission->value);
    }

    private function isProtected(Role $role): bool
    {
        return $role->name === RoleEnum::SuperAdmin->value || $role->isLockedSystemRole();
    }

    private function canManageResourceGrants(User $user, Role $role): bool
    {
        return $this->permissionResolver->isSuperAdmin($user)
            || app(DelegatedResourceAccessService::class)->canGrant($user, [(int) $role->id]);
    }
}
