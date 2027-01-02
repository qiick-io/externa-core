<?php

declare(strict_types=1);

namespace App\Actions\Roles;

use App\Enums\RoleEnum;
use App\Services\Authorization\AccessGroupUpgradePlanService;
use App\Services\Authorization\LegacyPermissionCacheService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Access\EffectivePermissionResolver as AccessPermissionResolver;
use Spatie\Permission\PermissionRegistrar;

/** Reclassifies existing groups and archives competing assignments under the upgrade writer fence. */
final readonly class BackfillAccessGroupsAction
{
    private const int MEMBER_COPY_BATCH_SIZE = 500;

    public function __construct(private AccessGroupUpgradePlanService $plans) {}

    /**
     * Copies memberships before archiving them and commits the audit records with the changes.
     */
    public function execute(): void
    {
        DB::transaction(function (): void {
            $plan = $this->plans->plan();

            foreach ($plan->groups as $group) {
                if ($group['protectedName'] !== null) {
                    $this->splitGroup($group['id'], $group['protectedName']);
                } else {
                    DB::table('user_groups')->where('id', $group['id'])->update(['is_instance' => true]);
                }
            }

            foreach ($plan->assignments as $assignment) {
                if ($assignment['groupId'] !== null) {
                    $this->archiveMembership($assignment['userId'], $assignment['groupId']);
                } elseif ($assignment['roleId'] !== null) {
                    $this->archiveDirectRole($assignment['userId'], $assignment['roleId']);
                }
            }
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(LegacyPermissionCacheService::class)->forget();
        app(AccessPermissionResolver::class)->flush();
    }

    private function splitGroup(int $groupId, string $protectedName): void
    {
        $original = DB::table('user_groups')->where('id', $groupId)->lockForUpdate()->firstOrFail();
        $superAdminRoles = DB::table('roles')->where('name', RoleEnum::SuperAdmin->value)->select('id');
        $movedRoles = DB::table('user_group_role')->where('user_group_id', $groupId)->whereIn('role_id', $superAdminRoles);

        if (! $movedRoles->exists()) {
            return;
        }

        $attributes = [
            'name' => $protectedName,
            'description' => $original->description,
            'is_instance' => true,
            'split_from_group_id' => $groupId,
            'created_at' => $original->created_at,
            'updated_at' => $original->updated_at,
            'deleted_at' => $original->deleted_at,
        ];

        if (Schema::hasColumn('user_groups', 'public_id')) {
            $attributes['public_id'] = (string) Str::uuid7();
        }

        $protectedGroupId = DB::table('user_groups')->insertGetId($attributes);

        // user_id is unique within one group, so it is a stable keyset cursor for the copy.
        DB::table('user_group_user')->where('user_group_id', $groupId)
            ->chunkById(self::MEMBER_COPY_BATCH_SIZE, function ($members) use ($protectedGroupId): void {
                DB::table('user_group_user')->insert($members->map(
                    fn (object $member): array => [...((array) $member), 'user_group_id' => $protectedGroupId],
                )->all());
            }, 'user_id');

        $movedRoles->update(['user_group_id' => $protectedGroupId]);

        activity('access')
            ->event('access_group_split')
            ->withProperties(['original_group_id' => $groupId, 'protected_group_id' => $protectedGroupId])
            ->log('Super-admin assignments moved to a protected group');
    }

    private function archiveMembership(int $userId, int $groupId): void
    {
        $membership = DB::table('user_group_user')->where('user_group_id', $groupId)->where('user_id', $userId);
        $original = $membership->lockForUpdate()->first();

        if ($original === null) {
            return;
        }

        $archivedAt = Date::now('UTC')->format('Y-m-d H:i:s');

        $roleIds = DB::table('user_group_role')->where('user_group_id', $groupId)->pluck('role_id')->all();

        if ($this->archive($userId, 'group:'.$groupId, [...((array) $original), 'role_ids' => $roleIds], $archivedAt)) {
            $membership->update(['expires_at' => $archivedAt]);
        }
    }

    private function archiveDirectRole(int $userId, int $roleId): void
    {
        $assignment = DB::table('model_has_roles')->where('model_type', AccessGroupUpgradePlanService::RELEASED_USER_MORPH_TYPE)
            ->where('model_id', $userId)->where('role_id', $roleId);

        foreach ($assignment->lockForUpdate()->get() as $original) {
            $teamId = $original->organisation_id ?? null;
            $archivedAt = Date::now('UTC')->format('Y-m-d H:i:s');

            if ($this->archive($userId, 'role:'.$roleId.':'.($teamId ?? ''), (array) $original, $archivedAt)) {
                $liveAssignments = clone $assignment;

                if (property_exists($original, 'organisation_id')) {
                    $liveAssignments->where('organisation_id', $teamId);
                }

                $liveAssignments->delete();
            }
        }
    }

    /** @param array<string, mixed> $original */
    private function archive(int $userId, string $sourceKey, array $original, string $archivedAt): bool
    {
        $archive = DB::table('archived_access_assignments');

        if ((clone $archive)->where('user_id', $userId)->where('source_key', $sourceKey)->exists()) {
            return false;
        }

        $archiveId = $archive->insertGetId([
            'user_id' => $userId,
            'source_key' => $sourceKey,
            'original_assignment' => json_encode($original, JSON_THROW_ON_ERROR),
            'archived_at' => $archivedAt,
        ]);

        activity('access')
            ->event('access_assignment_archived')
            ->withProperties([
                'archive_id' => $archiveId,
                'user_id' => $userId,
                'source_group_id' => $original['user_group_id'] ?? null,
                'role_id' => $original['role_id'] ?? null,
            ])
            ->log('Competing super-admin assignment archived');

        return true;
    }
}
