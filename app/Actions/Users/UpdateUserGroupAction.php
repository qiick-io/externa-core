<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\UserGroup;
use App\Services\Authorization\SuperAdminGuardService;

/** Keep group membership and role changes atomic with the administrator continuity check. */
final readonly class UpdateUserGroupAction
{
    public function __construct(private SuperAdminGuardService $continuity) {}

    /**
     * @param  list<int>|null  $userIds  Null leaves memberships intact.
     * @param  list<int>|null  $roleIds  Null leaves roles intact.
     */
    public function execute(UserGroup $group, string $name, ?string $description, ?array $userIds, ?array $roleIds): void
    {
        $this->continuity->preserveActiveSuperAdmin(function () use ($group, $name, $description, $userIds, $roleIds): void {
            $group->update([
                'name' => $name,
                'description' => $description,
            ]);

            // Only sync when the key is present (empty array = intentional clear).
            if ($userIds !== null) {
                $group->users()->sync($userIds);

                activity()
                    ->performedOn($group)
                    ->event('members_synced')
                    ->withProperties(['user_ids' => $userIds])
                    ->log('Group members synced');
            }

            if ($roleIds !== null) {
                $group->roles()->sync($roleIds);

                activity()
                    ->performedOn($group)
                    ->event('roles_synced')
                    ->withProperties(['role_ids' => $roleIds])
                    ->log('Group roles synced');
            }
        }, $roleIds !== null ? 'role_ids' : 'user_ids');
    }
}
