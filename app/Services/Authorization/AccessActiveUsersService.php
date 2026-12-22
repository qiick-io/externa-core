<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Qiick\Access\Contracts\ActiveUsersContract;

/** Supplies Externa's active human accounts to the Access policy. Scoped: one instance per request or job. */
final class AccessActiveUsersService implements ActiveUsersContract
{
    /** The one account whose activity is disregarded while its assignments are assessed. */
    private ?int $assessedUserId = null;

    /** @return Builder<Model> */
    public function query(): Builder
    {
        $users = $this->userModel();

        if ($this->assessedUserId !== null) {
            return $users->newQueryWithoutScopes()
                ->where(fn (Builder $accounts): Builder => $accounts
                    ->where(fn (Builder $active): Builder => $active->where('is_active', true)->whereNull('deleted_at'))
                    ->orWhere($users->getKeyName(), $this->assessedUserId))
                ->orderBy($users->getKeyName());
        }

        return $users->newQuery()->where('is_active', true)->orderBy($users->getKeyName());
    }

    /**
     * Only {@see EffectivePermissionResolverService::withAssignedAccess()} calls this; it also
     * keeps the verdict out of the resolver's cache.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $read
     * @return TResult
     */
    public function disregardingActivityOf(User $account, Closure $read): mixed
    {
        $previousUserId = $this->assessedUserId;
        $this->assessedUserId = $account->id;

        try {
            return $read();
        } finally {
            $this->assessedUserId = $previousUserId;
        }
    }

    private function userModel(): Model
    {
        return new User;
    }
}
