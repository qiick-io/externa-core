<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\LogsApplicationActivityTrait;
use Database\Factories\UserGroupFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Qiick\Access\Groups\UserGroup as AccessUserGroup;
use Qiick\Access\Groups\UserGroupAssignmentRelation;
use Spatie\Permission\PermissionRegistrar;

/**
 * Named group of users that can carry attached Spatie roles.
 */
class UserGroup extends AccessUserGroup
{
    /** @use HasFactory<UserGroupFactory> */
    use HasFactory, LogsApplicationActivityTrait;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
    ];

    protected static function booted(): void
    {
        static::creating(function (UserGroup $group): void {
            if ($group->is_instance === true) {
                return;
            }

            $teamId = app(PermissionRegistrar::class)->getPermissionsTeamId();
            $group->organisation_id ??= is_string($teamId) ? $teamId : Organisation::DEFAULT_ID;
        });
    }

    /** Existing links use numeric IDs. Access UUIDs identify the group in audit events. */
    public function getRouteKeyName(): string
    {
        return 'id';
    }

    /** @return BelongsToMany<User, $this, covariant Pivot> */
    public function users(): BelongsToMany
    {
        // The preflight also runs before the membership columns exist.
        if (! config()->boolean('permission.teams') && ! config()->boolean('access.resource_grants.enabled')) {
            return $this->belongsToMany(User::class, 'user_group_user')->using(UserGroupUser::class)->withTimestamps();
        }

        $member = $this->newRelatedInstance(User::class);
        $users = (new UserGroupAssignmentRelation(
            $member->newQuery(), $this, 'user_group_user', 'user_group_id', 'user_id', $this->getKeyName(), $member->getKeyName(), 'users',
        ))->withMembershipDetails();

        return config()->boolean('access.resource_grants.enabled')
            ? $users->withGuardedPivot()
            : $users->using(UserGroupUser::class);
    }

    /**
     * Resolve route binding including soft-deleted groups.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->withTrashed()
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }
}
