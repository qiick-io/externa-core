<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkUserActionRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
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

        $user->forceDelete();

        return redirect()
            ->route('users.index', ['trashed' => 1])
            ->with('success', __('User permanently deleted.'));
    }

    /**
     * Run a bulk delete, restore, or force-delete action on selected users.
     */
    public function bulkActions(BulkUserActionRequest $request): RedirectResponse
    {
        $action = $request->validated('action');
        $ids = $request->validated('ids');

        match ($action) {
            'delete' => $this->authorizedUsers('delete', User::query(), $ids)->delete(),
            'restore' => $this->authorizedUsers('restore', User::query()->onlyTrashed(), $ids)->restore(),
            'force_delete' => $this->authorizedUsers('forceDelete', User::query()->onlyTrashed(), $ids)->forceDelete(),
        };

        return redirect()
            ->back()
            ->with('success', __('Bulk action completed.'));
    }

    /**
     * The selected users, once the person may do this to every one of them.
     *
     * @param  Builder<User>  $users
     * @param  list<int|numeric-string>  $ids
     * @return Builder<User>
     */
    private function authorizedUsers(string $ability, Builder $users, array $ids): Builder
    {
        $selectedUsers = $users->whereIn('id', $ids)->get();

        foreach ($selectedUsers as $selectedUser) {
            Gate::authorize($ability, $selectedUser);
        }

        return (clone $users)->whereKey($selectedUsers->modelKeys());
    }
}
