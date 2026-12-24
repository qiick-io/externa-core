<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Authorization\DelegatedAccessCeilingService;
use App\Services\Authorization\EffectivePermissionResolverService;

/**
 * Admin decisions on user accounts.
 *
 * Each ability requires the same permission as its `permission:` route middleware
 * (super-admins pass through the resolver). Record abilities also need every permission
 * and grant of the account, so only a super-admin may touch a super-admin account.
 * Callers render a denial as a bare 403 (web) or their own error string (AI tools).
 */
final class UserPolicy
{
    public function __construct(
        private readonly EffectivePermissionResolverService $permissionResolver,
    ) {}

    public function viewAny(?User $user): bool
    {
        return $this->hasPermission($user, PermissionEnum::CanShowUsers);
    }

    public function create(?User $user): bool
    {
        return $this->hasPermission($user, PermissionEnum::CanCreateUsers);
    }

    public function update(?User $user, User $targetUser): bool
    {
        return $this->hasPermission($user, PermissionEnum::CanEditUsers)
            && $user instanceof User
            && app(DelegatedAccessCeilingService::class)->allowsUser($user, $targetUser);
    }

    /** Deleting an account takes its access away, so the caller must hold all of it. */
    public function delete(?User $user, User $targetUser): bool
    {
        return $this->hasPermission($user, PermissionEnum::CanDeleteUsers)
            && $user instanceof User
            && app(DelegatedAccessCeilingService::class)->allowsUser($user, $targetUser);
    }

    /** Restoring an account returns its access, so the caller must hold all of it. */
    public function restore(?User $user, User $targetUser): bool
    {
        return $this->hasPermission($user, PermissionEnum::CanRestoreUsers)
            && $user instanceof User
            && app(DelegatedAccessCeilingService::class)->allowsUser($user, $targetUser);
    }

    public function forceDelete(?User $user, User $targetUser): bool
    {
        return $this->hasPermission($user, PermissionEnum::CanForceDeleteUsers)
            && $user instanceof User
            && app(DelegatedAccessCeilingService::class)->allowsUser($user, $targetUser);
    }

    private function hasPermission(?User $user, PermissionEnum $permission): bool
    {
        return $user !== null && $this->permissionResolver->hasPermission($user, $permission->value);
    }
}
