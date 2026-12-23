<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\Activity;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Audit\Contracts\OrganisationResolverContract;

/** Applies the verified caller's organisation to admin queries before filtering or pagination. */
final class OrganisationScopeService implements OrganisationResolverContract
{
    public function __construct(private readonly EffectivePermissionResolverService $permissions) {}

    /** A pre-expansion model belongs to the single installation boundary. */
    public function organisation(User $user): string
    {
        $stored = $user->getAttributes()['organisation_id'] ?? null;

        return is_string($stored) ? $stored : Organisation::DEFAULT_ID;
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
        $column = $records->getModel()->qualifyColumn('organisation_id');

        if ($viewer === null) {
            return $records->whereNull($column)->whereNotNull($column);
        }

        return $this->permissions->isSuperAdmin($viewer) ? $records : $records->where($column, $this->organisation($viewer));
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
        return $subject?->getAttributes()['organisation_id']
            ?? $causer?->getAttributes()['organisation_id']
            ?? app(TeamContextContract::class)->currentId()
            ?? Organisation::DEFAULT_ID;
    }
}
