<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/** Find accounts whose access may change when a role, permission or group is written. */
final class AffectedAccessAccountsService
{
    /**
     * Include scheduled memberships and trashed groups as candidates. The effective resolver
     * decides which assignments apply to the account at the time of the write.
     *
     * @param  list<int>|QueryBuilder  $roleIds
     * @return Builder<User>
     */
    public function forRoles(array|QueryBuilder $roleIds): Builder
    {
        $direct = DB::table(config()->string('permission.table_names.model_has_roles'))
            ->where('model_type', (new User)->getMorphClass())
            ->whereIn('role_id', $roleIds)->select('model_id');
        $groups = DB::table('user_group_role')->whereIn('role_id', $roleIds)->select('user_group_id');

        return $this->forGroups($groups)->orWhereIn('id', $direct);
    }

    /**
     * @param  list<int>|QueryBuilder  $groupIds
     * @return Builder<User>
     */
    public function forGroups(array|QueryBuilder $groupIds): Builder
    {
        return User::withTrashed()->whereIn('id', DB::table('user_group_user')->whereIn('user_group_id', $groupIds)->select('user_id'));
    }

    /** @return Builder<User> */
    public function forPermission(int $permissionId): Builder
    {
        $direct = DB::table(config()->string('permission.table_names.model_has_permissions'))
            ->where('model_type', (new User)->getMorphClass())
            ->where('permission_id', $permissionId)->select('model_id');
        $roles = DB::table(config()->string('permission.table_names.role_has_permissions'))
            ->where('permission_id', $permissionId)->select('role_id');

        return $this->forRoles($roles)->orWhereIn('id', $direct);
    }

    /**
     * Cascading a collection deletion removes its grants from every role.
     *
     * @param  list<int>  $collectionIds
     * @return Builder<User>
     */
    public function forCollections(array $collectionIds): Builder
    {
        return $this->forRoles(DB::table('collection_permissions')->whereIn('collection_id', $collectionIds)->select('role_id'));
    }
}
