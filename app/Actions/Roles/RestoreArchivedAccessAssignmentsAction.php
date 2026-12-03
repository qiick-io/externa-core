<?php

declare(strict_types=1);

namespace App\Actions\Roles;

use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Qiick\Access\EffectivePermissionResolver as AccessPermissionResolver;
use Spatie\Permission\PermissionRegistrar;

/** Reinstates archived access after removal of every live or scheduled super-admin assignment. */
final class RestoreArchivedAccessAssignmentsAction
{
    /**
     * Restores the archived role rows and membership windows atomically and audits each restoration.
     *
     * @throws LogicException If an assignment has since changed or the user still holds super-admin.
     */
    public function execute(int $userId): int
    {
        $restored = DB::transaction(function () use ($userId): int {
            $user = User::query()->where('is_active', true)->lockForUpdate()->find($userId);

            if ($user === null) {
                throw new LogicException('Restore archived assignments only for an active user.');
            }
            $superAdminRoles = DB::table('roles')->where('name', RoleEnum::SuperAdmin->value)->select('id');
            $direct = DB::table('model_has_roles')->where('model_id', $userId)
                ->where('model_type', $user->getMorphClass())->whereIn('role_id', clone $superAdminRoles);
            $groups = DB::table('user_group_user')
                ->join('user_groups', 'user_groups.id', '=', 'user_group_user.user_group_id')
                ->join('user_group_role', 'user_group_role.user_group_id', '=', 'user_groups.id')
                ->where('user_group_user.user_id', $userId)
                ->whereNull('user_groups.deleted_at')
                ->whereIn('user_group_role.role_id', $superAdminRoles)
                ->where(function (Builder $window): void {
                    $window->whereNull('user_group_user.expires_at')->orWhere('user_group_user.expires_at', '>', Date::now('UTC'));
                });

            if ($direct->exists() || $groups->exists()) {
                throw new LogicException('Remove every super-admin assignment before restoring archived assignments.');
            }

            $archives = DB::table('archived_access_assignments')
                ->where('user_id', $userId)->whereNull('restored_at')->orderBy('id')->lockForUpdate()->get();

            foreach ($archives as $archive) {
                $original = json_decode((string) $archive->original_assignment, true, flags: JSON_THROW_ON_ERROR);

                if (! is_array($original)) {
                    throw new LogicException('The archived assignment is invalid.');
                }

                if (isset($original['user_group_id'])) {
                    $this->restoreMembership($userId, $original, (string) $archive->archived_at);
                } else {
                    $this->restoreDirectRole($user, $original);
                }

                DB::table('archived_access_assignments')->where('id', $archive->id)
                    ->update(['restored_at' => Date::now('UTC')]);

                activity('access')
                    ->event('access_assignment_restored')
                    ->withProperties(['archive_id' => $archive->id, 'user_id' => $userId, 'source_group_id' => $original['user_group_id'] ?? null])
                    ->log('Archived access assignment restored');
            }

            return $archives->count();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(EffectivePermissionResolverService::class)->forget();
        app(AccessPermissionResolver::class)->flush();

        return $restored;
    }

    /** @param array<mixed> $original */
    private function restoreMembership(int $userId, array $original, string $archivedAt): void
    {
        $groupId = $original['user_group_id'];
        $group = DB::table('user_groups')->where('id', $groupId)->whereNull('deleted_at')->lockForUpdate()->first();
        $roles = DB::table('user_group_role')->where('user_group_id', $groupId)->pluck('role_id')->all();
        $archivedRoles = $original['role_ids'] ?? [];

        if ($group === null || ! is_array($archivedRoles) || array_diff($roles, $archivedRoles) !== []) {
            throw new LogicException('The original group is unavailable or has new roles. Review membership manually.');
        }

        $membership = DB::table('user_group_user')->where('user_id', $userId)
            ->where('user_group_id', $groupId)->where('expires_at', $archivedAt);

        if ($membership->update(['expires_at' => $original['expires_at'] ?? null]) !== 1) {
            throw new LogicException('The original group membership has changed. Review membership manually.');
        }
    }

    /** @param array<mixed> $original */
    private function restoreDirectRole(User $user, array $original): void
    {
        $role = DB::table('roles')->where('id', $original['role_id'] ?? null)->first();

        if ($role === null || $role->name === RoleEnum::SuperAdmin->value) {
            throw new LogicException('The original role is unavailable. Review the assignment manually.');
        }

        $assignment = ['model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'role_id' => $role->id];

        if (Schema::hasColumn('model_has_roles', 'organisation_id')) {
            $organisation = $original['organisation_id'] ?? $role->organisation_id ?? null;

            if (! is_string($organisation) || $organisation === '') {
                throw new LogicException('The original assignment has no valid organisation.');
            }

            $assignment['organisation_id'] = $organisation;
        }

        if (! DB::table('model_has_roles')->where($assignment)->exists()) {
            DB::table('model_has_roles')->insert($assignment);
        }
    }
}
