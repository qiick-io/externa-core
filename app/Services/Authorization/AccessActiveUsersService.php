<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Qiick\Access\Contracts\ActiveUsersContract;

/** Supplies Externa's active human accounts to the Access policy. */
final class AccessActiveUsersService implements ActiveUsersContract
{
    /** @return Builder<Model> */
    public function query(): Builder
    {
        $users = $this->userModel();

        return $users->newQuery()->where('is_active', true)->orderBy($users->getKeyName());
    }

    private function userModel(): Model
    {
        return new User;
    }
}
