<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Authorization\SuperAdminGuardService;
use App\Services\Users\UserErasureService;
use Illuminate\Support\Facades\Gate;

/** Applies an authorised batch through the same user lifecycle as the single-record actions. */
final readonly class ApplyBulkUserAction
{
    public function __construct(
        private OrganisationScopeService $organisations,
        private EffectivePermissionResolverService $permissions,
        private OidcBreakGlassContinuityService $continuity,
        private SuperAdminGuardService $superAdmins,
        private UserErasureService $erasure,
    ) {}

    /**
     * @param  list<int>  $userIds
     */
    public function execute(User $viewer, string $action, array $userIds): void
    {
        if ($action === 'force_delete') {
            $users = $this->organisations->restrict(User::onlyTrashed(), $viewer)->whereIn('id', $userIds)->orderBy('id')->get();
            foreach ($users as $user) {
                Gate::forUser($viewer)->authorize('forceDelete', $user);
            }

            foreach ($users as $user) {
                $this->erasure->erase($user);
            }

            return;
        }

        $this->superAdmins->preserveActiveSuperAdmin(function () use ($viewer, $action, $userIds): void {
            if ($action === 'restore') {
                $this->permissions->forget();
            }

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

                Gate::forUser($viewer)->authorize('delete', $user);
                $this->continuity->assertCanDeactivateOrDelete($user);
                $user->delete();
            }
        });
    }
}
