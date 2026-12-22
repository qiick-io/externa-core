<?php

namespace App\Ai\Concerns;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\RequestActorResolverService;
use App\Services\Authorization\SuperAdminGuardService;

/**
 * Permission gate helpers for AI tools returning English machine-error strings.
 */
trait ChecksAiPermissionsTrait
{
    /**
     * Return an error string when the user lacks the permission, or null when allowed.
     */
    protected function requirePermission(PermissionEnum $permission): ?string
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return 'Error: Unauthenticated.';
        }

        if (! app(EffectivePermissionResolverService::class)->hasPermission($user, $permission->value)) {
            return 'Error: Missing permission ('.$permission->value.'). You cannot perform this operation.';
        }

        return null;
    }

    /** Require a browser instance administrator for a write without delegated access comparison. */
    protected function requireInstanceAdmin(): ?string
    {
        return ! app(RequestActorResolverService::class)->hasApiAccess()
            && app(SuperAdminGuardService::class)->canManageSuperAdmins($this->authenticatedUser())
                ? null
                : 'Error: This action requires an instance administrator.';
    }

    /**
     * Authenticated user for tool execution, or null when guest.
     */
    protected function authenticatedUser(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
