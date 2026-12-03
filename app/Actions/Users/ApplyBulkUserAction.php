<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use App\Services\Authorization\OrganisationScopeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Applies an authorised batch through the same user lifecycle as the single-record actions. */
final readonly class ApplyBulkUserAction
{
    public function __construct(
        private OrganisationScopeService $organisations,
        private OidcBreakGlassContinuityService $continuity,
    ) {}

    /**
     * @param  list<int>  $userIds
     */
    public function execute(User $viewer, string $action, array $userIds): void
    {
        DB::transaction(function () use ($viewer, $action, $userIds): void {
            $users = $this->organisations->restrict(User::query(), $viewer)->whereIn('id', $userIds)->orderBy('id')->lockForUpdate();

            if ($action !== 'delete') {
                $users->onlyTrashed();
            }

            foreach ($users->get() as $user) {
                if ($action === 'restore') {
                    Gate::forUser($viewer)->authorize('restore', $user);
                    $user->restore();

                    continue;
                }

                Gate::forUser($viewer)->authorize($action === 'force_delete' ? 'forceDelete' : 'delete', $user);
                $this->continuity->assertCanDeactivateOrDelete($user);

                if ($action === 'force_delete') {
                    $user->forceDelete();
                } else {
                    $user->delete();
                }
            }
        });
    }
}
