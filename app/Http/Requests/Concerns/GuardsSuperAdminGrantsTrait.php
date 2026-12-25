<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\SuperAdminGuardService;
use Illuminate\Validation\Validator;

/**
 * Rejects grants beyond the actor's current roles, including roles inherited from a group.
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

        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $permissions = app(EffectivePermissionResolverService::class);
        $actor = $this->user();
        $roleIds = array_values(array_map(intval(...), (array) $this->input('role_ids', [])));
        $groupIds = (array) $this->input('group_ids', []);
        $targetUser = $this->route('user');
        if ($targetUser instanceof User) {
            $roleIds = array_values(array_diff($roleIds, $targetUser->roles()->pluck('roles.id')->all()));
            $groupIds = array_diff($groupIds, $targetUser->groups()->pluck('user_groups.id')->all());
        }

        $group = $this->route('group');
        if ($group instanceof UserGroup) {
            $currentRoleIds = $group->roles()->pluck('roles.id')->map(intval(...))->all();
            $memberIds = array_map(intval(...), (array) $this->input('user_ids', []));
            $currentMemberIds = $group->users()->pluck('users.id')->map(intval(...))->all();

            $removedRoleIds = match (true) {
                $this->has('user_ids') && array_diff($currentMemberIds, $memberIds) !== [] => $currentRoleIds,
                $this->has('role_ids') => array_values(array_diff($currentRoleIds, $roleIds)),
                default => [],
            };

            if (array_diff($memberIds, $currentMemberIds) !== []) {
                $roleIds = $this->has('role_ids') ? $roleIds : $currentRoleIds;
            } else {
                $roleIds = array_values(array_diff($roleIds, $currentRoleIds));
            }

            // Taking access away needs the same authority as granting it.
            if (! $permissions->canGrantRoles($actor, $removedRoleIds)) {
                $validator->errors()->add('role_ids', __('You can only take away roles you hold.'));

                return;
            }
        }

        if (! $permissions->canGrantRoles($actor, $roleIds)) {
            $validator->errors()->add('role_ids', __('You can only grant roles you hold.'));
        }

        foreach (UserGroup::withTrashed()->whereKey($groupIds)->with('roles')->get() as $assignedGroup) {
            if (! $permissions->canGrantRoles($actor, $assignedGroup->roles->pluck('id')->map(intval(...))->all())) {
                $validator->errors()->add('group_ids', __('You can only grant groups whose roles you hold.'));

                break;
            }
        }
    }
}
