<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Models\User;
use App\Services\Authorization\DelegatedAccessCeilingService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Validation\Validator;

/**
 * Rejects super-admin grants in user / group form requests unless the actor is a super-admin.
 *
 * Covers both direct grants (`role_ids` containing super-admin) and indirect ones
 * (`group_ids` pointing at a group that carries the super-admin role).
 */
trait GuardsSuperAdminGrantsTrait
{
    /**
     * Validator "after" hook: add a field error for every super-admin grant the actor may not make.
     */
    protected function rejectSuperAdminGrants(Validator $validator): void
    {
        $superAdminGuard = app(SuperAdminGuardService::class);

        if ($superAdminGuard->canManageSuperAdmins($this->user())) {
            return;
        }

        $message = __('Only a super-admin can grant super-admin access.');

        if ($superAdminGuard->hasSuperAdminRole((array) $this->input('role_ids', []))) {
            $validator->errors()->add('role_ids', $message);
        }

        if ($superAdminGuard->hasSuperAdminGroup((array) $this->input('group_ids', []))) {
            $validator->errors()->add('group_ids', $message);
        }

        if (! $this->routeIs('users.store', 'users.update') || $validator->errors()->isNotEmpty()
            || ! $this->hasAny(['role_ids', 'group_ids'])) {
            return;
        }

        $actor = $this->user();
        $target = $this->route('user');
        $target = $target instanceof User ? $target : null;
        $roleIds = $this->has('role_ids') ? $this->array('role_ids') : ($target?->roles()->pluck('roles.id')->all() ?? []);
        $groupIds = $this->has('group_ids') ? $this->array('group_ids') : ($target?->groups()->withTrashed()->pluck('user_groups.id')->all() ?? []);
        if (! $actor instanceof User || ! app(DelegatedAccessCeilingService::class)->allowsAssignments(
            $actor, $target, array_values(array_map(intval(...), $roleIds)), array_values(array_map(intval(...), $groupIds)),
        )) {
            $validator->errors()->add($this->has('role_ids') ? 'role_ids' : 'group_ids', __('You can only grant access within your own permissions.'));
        }
    }
}
