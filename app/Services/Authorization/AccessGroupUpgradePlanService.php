<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Data\AccessGroupUpgradePlanData;
use App\Enums\RoleEnum;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Reads the released assignment tables to plan a permission-preserving group upgrade. */
final class AccessGroupUpgradePlanService
{
    /** Stored discriminator in legacy Spatie assignment rows. */
    public const string RELEASED_USER_MORPH_TYPE = 'App\\Models\\User';

    public function plan(): AccessGroupUpgradePlanData
    {
        $superAdminRoles = DB::table('roles')->where('name', RoleEnum::SuperAdmin->value)->select('id');
        $groupHasRole = DB::table('user_group_role')
            ->whereColumn('user_group_role.user_group_id', 'user_groups.id')
            ->whereIn('role_id', clone $superAdminRoles);
        $groupHasOtherRole = DB::table('user_group_role')
            ->whereNotIn('role_id', clone $superAdminRoles);
        // Flag other roles per planned group in SQL instead of reading every group's role links.
        $otherRole = (clone $groupHasOtherRole)->select('user_group_role.user_group_id')->whereColumn('user_group_role.user_group_id', 'user_groups.id')->limit(1);

        $groups = DB::table('user_groups')->select('id', 'name')->selectSub($otherRole, 'has_other_role')
            ->whereExists(clone $groupHasRole)->orderBy('id');

        if (Schema::hasColumn('user_groups', 'is_instance')) {
            $groups->where('is_instance', false);
        }

        $groupPlans = [];
        $plannedNames = [];

        foreach ($groups->get() as $group) {
            $protectedName = $group->has_other_role !== null
                ? $this->splitName((string) $group->name, (int) $group->id, $plannedNames)
                : null;

            if ($protectedName !== null) {
                $plannedNames[] = $protectedName;
            }

            $groupPlans[] = [
                'id' => (int) $group->id,
                'name' => (string) $group->name,
                'protectedName' => $protectedName,
            ];
        }

        $hasExpiry = Schema::hasColumn('user_group_user', 'expires_at');
        $memberships = DB::table('user_group_user')->join('user_groups', 'user_groups.id', '=', 'user_group_user.user_group_id');

        if ($hasExpiry) {
            $memberships->where(function (Builder $window): void {
                $window->whereNull('user_group_user.expires_at')->orWhere('user_group_user.expires_at', '>', Date::now('UTC'));
            });
        }

        $directAssignments = DB::table('model_has_roles')->where('model_type', self::RELEASED_USER_MORPH_TYPE);
        $groupHolders = (clone $memberships)->whereNull('user_groups.deleted_at')
            ->whereExists(clone $groupHasRole)->select('user_group_user.user_id');
        $holders = (clone $directAssignments)->whereIn('role_id', clone $superAdminRoles)->select('model_id')->union($groupHolders);
        $memberships->whereIn('user_group_user.user_id', clone $holders)
            ->whereExists($groupHasOtherRole->whereColumn('user_group_role.user_group_id', 'user_groups.id'))
            ->select('user_group_user.user_id', 'user_group_user.user_group_id');
        $directAssignments->whereIn('model_id', $holders)->whereNotIn('role_id', $superAdminRoles)
            ->select('model_id', 'role_id');

        $assignmentPlans = [];

        foreach ($memberships->orderBy('user_group_user.user_id')->orderBy('user_group_user.user_group_id')->get() as $membership) {
            $assignmentPlans[] = ['userId' => (int) $membership->user_id, 'groupId' => (int) $membership->user_group_id, 'roleId' => null];
        }

        foreach ($directAssignments->orderBy('model_id')->orderBy('role_id')->get() as $assignment) {
            $assignmentPlans[] = ['userId' => (int) $assignment->model_id, 'groupId' => null, 'roleId' => (int) $assignment->role_id];
        }

        return new AccessGroupUpgradePlanData($groupPlans, $assignmentPlans);
    }

    /** @param list<string> $plannedNames Protected names reserved earlier in this run. */
    private function splitName(string $originalName, int $groupId, array $plannedNames): string
    {
        $suffix = ' (super-admin)';
        $name = mb_substr($originalName, 0, 255 - mb_strlen($suffix)).$suffix;
        $suffixCount = 0;

        while (in_array(mb_strtolower($name), array_map(mb_strtolower(...), $plannedNames), true)
            || DB::table('user_groups')->where('name', $name)->exists()) {
            $suffixCount++;
            $suffix = " (super-admin {$groupId}-{$suffixCount})";
            $name = mb_substr($originalName, 0, 255 - mb_strlen($suffix)).$suffix;
        }

        return $name;
    }
}
