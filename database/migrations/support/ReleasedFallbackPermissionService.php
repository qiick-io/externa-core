<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Reads the installed role and permission tables for the one-time Spatie fallback import. */
final class ReleasedFallbackPermissionService
{
    private const string USER_MORPH_TYPE = 'App\\Models\\User';

    /** @return array{isSuperAdmin: bool, roleIds: list<int>, roleNames: list<string>, permissionNames: list<string>} */
    public function forMember(int $userId, int|string|null $team): array
    {
        $directRoles = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', self::USER_MORPH_TYPE)->where('model_has_roles.model_id', $userId);
        $groupRoles = $this->groupRoles($userId);

        $superAdminHoldings = (clone $directRoles)->whereNull('roles.organisation_id')->pluck('roles.name')
            ->merge((clone $groupRoles)->where('user_groups.is_instance', true)->whereNull('roles.organisation_id')->pluck('roles.name'));

        $isSuperAdmin = $superAdminHoldings->containsStrict('super-admin')
            && (clone $directRoles)->pluck('roles.name')->merge((clone $groupRoles)->pluck('roles.name'))
                ->every(fn (mixed $name): bool => $name === 'super-admin');

        $localDirectRoles = (clone $directRoles)->where('model_has_roles.organisation_id', $team)
            ->where(fn (Builder $roles) => $roles->whereNull('roles.organisation_id')->orWhere('roles.organisation_id', $team));
        $localGroupRoles = (clone $groupRoles)
            ->where(function (Builder $groups) use ($team): void {
                $groups->where('user_groups.is_instance', true)->orWhereNull('user_groups.organisation_id');

                if ($team !== null) {
                    $groups->orWhere('user_groups.organisation_id', $team);
                }
            })
            ->where(fn (Builder $roles) => $roles->whereNull('roles.organisation_id')->orWhere('roles.organisation_id', $team));

        $roles = $localDirectRoles->get(['roles.id', 'roles.name'])->merge($localGroupRoles->get(['roles.id', 'roles.name']))->unique('id');
        $nonSuperAdminRoles = $roles->reject(fn (object $role): bool => $role->name === 'super-admin')->pluck('id');
        $permissionIds = DB::table('model_has_permissions')->where('model_type', self::USER_MORPH_TYPE)
            ->where('model_id', $userId)->where('organisation_id', $team)->select('permission_id')
            ->union(DB::table('role_has_permissions')->whereIn('role_id', $nonSuperAdminRoles)->select('permission_id'));
        $permissions = DB::table('permissions')->whereIn('id', $permissionIds)->pluck('name')->filter(static fn (mixed $name): bool => is_string($name));

        $roleIds = array_values($roles->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all());
        sort($roleIds, SORT_STRING);
        $roleNames = $roles->pluck('name')->filter(static fn (mixed $name): bool => is_string($name))->all();
        if ($isSuperAdmin) {
            $roleNames[] = 'super-admin';
        }

        return [
            'isSuperAdmin' => $isSuperAdmin,
            'roleIds' => $roleIds,
            'roleNames' => array_values(array_unique($roleNames)),
            'permissionNames' => array_values($permissions->all()),
        ];
    }

    private function groupRoles(int $userId): Builder
    {
        $now = now('UTC');

        return DB::table('user_group_user')
            ->join('user_groups', 'user_groups.id', '=', 'user_group_user.user_group_id')
            ->join('user_group_role', 'user_group_role.user_group_id', '=', 'user_groups.id')
            ->join('roles', 'roles.id', '=', 'user_group_role.role_id')
            ->where('user_group_user.user_id', $userId)->whereNull('user_groups.deleted_at')
            ->where(fn (Builder $starts) => $starts->whereNull('user_group_user.starts_at')->orWhere('user_group_user.starts_at', '<=', $now))
            ->where(fn (Builder $ends) => $ends->whereNull('user_group_user.expires_at')->orWhere('user_group_user.expires_at', '>', $now))
            ->where(fn (Builder $scope) => $scope->whereNull('roles.organisation_id')->orWhereColumn('roles.organisation_id', 'user_groups.organisation_id'));
    }
}
