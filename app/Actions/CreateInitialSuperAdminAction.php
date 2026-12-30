<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\InitialSuperAdminData;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Hash;
use Qiick\Access\AccessAuthorityLockService;

/**
 * Creates the first direct super-admin without changing an existing account or grant.
 */
class CreateInitialSuperAdminAction
{
    /**
     * Return null when an administrator already exists or the email is taken.
     */
    public function execute(#[\SensitiveParameter] InitialSuperAdminData $data): ?User
    {
        $connection = (new User)->getConnection();
        AccessAuthorityLockService::assertCommittedIsolation($connection);

        return $connection->transaction(function () use ($connection, $data): ?User {
            AccessAuthorityLockService::acquire($connection);

            if ($this->hasSuperAdminAssignment()) {
                return null;
            }

            // The email stays reserved when the account is soft-deleted.
            $user = User::withTrashed()->firstOrNew(['email' => User::normaliseEmail($data->email)]);

            if ($user->exists) {
                return null;
            }

            $user->first_name = $data->firstName;
            $user->last_name = $data->lastName;
            $user->password = Hash::make($data->password);
            $user->email_verified_at = now();
            $user->is_email_verification_exempt = true;
            $user->is_active = true;
            $user->save();
            $user->assignRole(RoleEnum::SuperAdmin->value);

            return $user;
        }, attempts: 3);
    }

    /** Existing assignments reserve bootstrap even when the member is inactive. */
    private function hasSuperAdminAssignment(): bool
    {
        $isSuperAdminRole = fn (Builder $roles): Builder => $roles->where('name', RoleEnum::SuperAdmin->value);
        $includesDeletedUsers = fn (Builder $users): Builder => $users->withoutGlobalScope(SoftDeletingScope::class);

        return Role::query()->where($isSuperAdminRole)->whereHas('users', $includesDeletedUsers)->exists()
            || UserGroup::query()->whereHas('roles', $isSuperAdminRole)->whereHas('users', $includesDeletedUsers)->exists();
    }
}
