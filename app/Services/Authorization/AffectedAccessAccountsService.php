<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\CollectionPermission;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Find accounts whose access may change when a role, permission or group is written. */
final class AffectedAccessAccountsService
{
    /**
     * Include scheduled memberships and trashed groups as candidates. The effective resolver
     * decides which assignments apply to the account at the time of the write.
     *
     * @param  list<int>  $roleIds
     * @return list<int>
     */
    public function forRoles(array $roleIds): array
    {
        if ($roleIds === []) {
            return [];
        }

        $direct = DB::table(config()->string('permission.table_names.model_has_roles'))
            ->where('model_type', (new User)->getMorphClass())
            ->whereIn('role_id', $roleIds)->pluck('model_id')->map(intval(...))->all();
        $groups = DB::table('user_group_role')->whereIn('role_id', $roleIds)->pluck('user_group_id')->map(intval(...))->all();

        return [...array_values($direct), ...$this->forGroups(array_values($groups))];
    }

    /**
     * @param  list<int>  $groupIds
     * @return list<int>
     */
    public function forGroups(array $groupIds): array
    {
        return array_values(DB::table('user_group_user')->whereIn('user_group_id', $groupIds)->pluck('user_id')->map(intval(...))->all());
    }

    /** @return list<int> */
    public function forPermission(int $permissionId): array
    {
        $direct = DB::table(config()->string('permission.table_names.model_has_permissions'))
            ->where('model_type', (new User)->getMorphClass())
            ->where('permission_id', $permissionId)->pluck('model_id')->map(intval(...))->all();
        $roles = DB::table(config()->string('permission.table_names.role_has_permissions'))
            ->where('permission_id', $permissionId)->pluck('role_id')->map(intval(...))->all();

        return [...array_values($direct), ...$this->forRoles(array_values($roles))];
    }

    /**
     * Cascading a collection deletion removes its grants from every role.
     *
     * @param  list<int>  $collectionIds
     * @return list<int>
     */
    public function forCollections(array $collectionIds): array
    {
        $roles = CollectionPermission::query()->whereIn('collection_id', $collectionIds)->pluck('role_id')->map(intval(...))->all();

        return $this->forRoles(array_values($roles));
    }
}
