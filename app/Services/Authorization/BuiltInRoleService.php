<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\Role;

/**
 * Tells the built-in admin role from one that took its name. A role manager could once rename the
 * seeded role and create another one called `admin`, which the application then treats as built in.
 */
final class BuiltInRoleService
{
    /** The role named `admin`, when a person created it. */
    public function takenAdminRole(): ?Role
    {
        $admin = Role::query()->where('name', RoleEnum::Admin->value)
            ->where('guard_name', (string) config('auth.defaults.guard', 'web'))->first();

        return $admin !== null && $this->isCreatedByPerson($admin) ? $admin : null;
    }

    /** The seeder creates the built-in roles, and its activity entries have no causer. */
    public function isCreatedByPerson(Role $role): bool
    {
        return Activity::query()->forSubject($role)->where('event', 'created')->whereNotNull('causer_id')->exists();
    }
}
