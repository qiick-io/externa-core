<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\InitialSuperAdminData;
use App\Enums\RoleEnum;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * Creates the first super-admin when missing; never rewrites an existing user (#821).
 */
class CreateInitialSuperAdminAction
{
    /**
     * Insert the admin when the email is unused; leave any existing row untouched.
     */
    public function execute(#[\SensitiveParameter] InitialSuperAdminData $data): ?User
    {
        // Canonical email, trashed rows included: the unique index covers both (users standard).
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
    }
}
