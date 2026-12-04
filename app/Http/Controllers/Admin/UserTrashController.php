<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Users\ApplyBulkUserAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkUserActionRequest;
use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Admin trash for application users: restore, permanent delete, and bulk actions.
 */
class UserTrashController extends Controller
{
    /**
     * Restore a soft-deleted user.
     */
    public function restore(User $user): RedirectResponse
    {
        abort_unless(Gate::allows('restore', $user), 403);

        $user->restore();

        return redirect()
            ->route('users.index', ['trashed' => 1])
            ->with('success', __('User restored.'));
    }

    /**
     * Permanently delete a soft-deleted user.
     */
    public function forceDelete(User $user): RedirectResponse
    {
        abort_unless(Gate::allows('forceDelete', $user), 403);

        app(OidcBreakGlassContinuityService::class)->assertCanDeactivateOrDelete($user);

        $user->forceDelete();

        return redirect()
            ->route('users.index', ['trashed' => 1])
            ->with('success', __('User permanently deleted.'));
    }

    /**
     * Run a bulk delete, restore, or force-delete action on selected users.
     */
    public function bulkActions(BulkUserActionRequest $request, ApplyBulkUserAction $apply): RedirectResponse
    {
        $action = $request->validated('action');
        $ids = $request->validated('ids');
        $viewer = $request->user();
        abort_unless($viewer instanceof User, 403);
        $apply->execute($viewer, $action, array_values(array_map(intval(...), $ids)));

        return redirect()
            ->back()
            ->with('success', __('Bulk action completed.'));
    }
}
