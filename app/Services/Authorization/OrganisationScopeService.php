<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\Activity;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Audit\Contracts\OrganisationResolverContract;

/** Applies the verified caller's organisation to admin queries before filtering or pagination. */
final class OrganisationScopeService implements OrganisationResolverContract
{
    public function __construct(private readonly EffectivePermissionResolverService $permissions) {}

    /**
     * The oldest membership counts, and the user model keeps it for the rest of the request. A user
     * without a membership belongs to the default organisation: an older release can still create
     * users while the upgrade runs.
     *
     * shortcut: the oldest membership, use the selected one when members can switch organisation.
     */
    public function organisation(User $user): string
    {
        $user->loadMissing('organisations');

        return $user->organisations->first()->id ?? Organisation::DEFAULT_ID;
    }

    /**
     * Limit a query on the users table to one organisation, by the same rule as organisation().
     *
     * @param  Builder<User>|QueryBuilder  $users
     */
    public function whereMember(Builder|QueryBuilder $users, string $organisation): void
    {
        $users->where(function (Builder|QueryBuilder $boundary) use ($organisation): void {
            $boundary->whereExists(fn (QueryBuilder $membership) => $membership->from('organisation_user')
                ->whereColumn('organisation_user.user_id', 'users.id')
                ->where('organisation_user.organisation_id', $organisation)
                ->whereNotExists(fn (QueryBuilder $older) => $older->from('organisation_user', 'older_membership')
                    ->whereColumn('older_membership.user_id', 'organisation_user.user_id')
                    ->whereColumn('older_membership.id', '<', 'organisation_user.id')));

            if ($organisation === Organisation::DEFAULT_ID) {
                $boundary->orWhereNotExists(fn (QueryBuilder $membership) => $membership->from('organisation_user')
                    ->whereColumn('organisation_user.user_id', 'users.id'));
            }
        });
    }

    public function userExistsInOrganisation(string $organisation): Exists
    {
        return Rule::exists('users', 'id')->where(fn (QueryBuilder $users) => $this->whereMember($users, $organisation));
    }

    public function canAccess(?User $viewer, ?string $organisation): bool
    {
        return $viewer !== null && ($this->organisation($viewer) === $organisation || $this->permissions->isSuperAdmin($viewer));
    }

    /** Validate submitted assignment identifiers in the target team, including approved instance assignments. */
    public function existsInOrganisation(string $table, ?string $organisation, bool $canUseInstance = false): Exists
    {
        return Rule::exists($table, 'id')->where(function ($query) use ($organisation, $canUseInstance): void {
            $query->where(function ($boundary) use ($organisation, $canUseInstance): void {
                $boundary->where('organisation_id', $organisation);

                if ($canUseInstance) {
                    $boundary->orWhereNull('organisation_id');
                }
            });
        });
    }

    /** @template Result
     * @param  \Closure(): Result  $work
     * @return Result
     */
    public function runInOrganisation(string $organisation, \Closure $work): mixed
    {
        $teams = app(TeamContextContract::class);
        $previousTeam = $teams->currentId();

        if ($organisation === $previousTeam) {
            return $work();
        }

        $teams->switchTo($organisation);

        try {
            return $work();
        } finally {
            $teams->switchTo($previousTeam);
        }
    }

    /**
     * @template Record of Model
     *
     * @param  Builder<Record>  $records
     * @return Builder<Record>
     */
    public function restrict(Builder $records, ?User $viewer): Builder
    {
        $model = $records->getModel();
        $column = $model->qualifyColumn('organisation_id');

        if ($viewer === null) {
            return $records->whereKey([]);
        }

        if ($this->permissions->isSuperAdmin($viewer)) {
            return $records;
        }

        if ($model instanceof User) {
            $this->whereMember($records->getQuery(), $this->organisation($viewer));

            return $records;
        }

        return $records->where($column, $this->organisation($viewer));
    }

    /** @return Builder<Activity> */
    public function activityFor(?User $viewer): Builder
    {
        $records = $this->restrict(Activity::query(), $viewer);
        $visibleUsers = fn (MorphTo $relation) => $relation->constrain([
            User::class => fn (Builder $users) => $this->restrict($users, $viewer),
        ]);

        return $records->with(['causer' => $visibleUsers, 'subject' => $visibleUsers]);
    }

    /** The subject decides where a cross-organisation administrator's write is recorded. */
    public function resolve(?Model $subject, ?Model $causer): string
    {
        return $this->recordOrganisation($subject)
            ?? $this->recordOrganisation($causer)
            ?? (string) (app(TeamContextContract::class)->currentId() ?? Organisation::DEFAULT_ID);
    }

    private function recordOrganisation(?Model $record): ?string
    {
        return $record instanceof User ? $this->organisation($record) : ($record?->getAttributes()['organisation_id'] ?? null);
    }
}
