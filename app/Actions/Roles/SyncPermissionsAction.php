<?php

declare(strict_types=1);

namespace App\Actions\Roles;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Activity;
use App\Models\Role;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Registers application permissions and grants new ones to the existing built-in admin role. */
final class SyncPermissionsAction
{
    /** @return list<string> Newly created permissions granted to an existing admin role. */
    public function execute(): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $guard = (string) config('auth.defaults.guard', 'web');
        $createdNames = [];

        foreach (PermissionEnum::values() as $name) {
            $permission = Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => $guard]);

            if ($permission->wasRecentlyCreated) {
                $createdNames[] = $name;
            }
        }

        if ($createdNames === []) {
            return [];
        }

        $admin = Role::query()->where('name', RoleEnum::Admin->value)->where('guard_name', $guard)->first();

        if ($admin === null || $this->isCreatedByPerson($admin)) {
            return [];
        }

        // Operators may have removed old permissions deliberately.
        $admin->givePermissionTo($createdNames);

        return $createdNames;
    }

    /**
     * The role named `admin` when a person created it. A role manager could once rename the seeded
     * role and take its name, and the application would treat the new role as the built-in one.
     */
    public function takenAdminRole(): ?Role
    {
        $admin = Role::query()->where('name', RoleEnum::Admin->value)
            ->where('guard_name', (string) config('auth.defaults.guard', 'web'))->first();

        return $admin !== null && $this->isCreatedByPerson($admin) ? $admin : null;
    }

    /** The seeder creates the built-in roles, and its activity entries have no causer. */
    private function isCreatedByPerson(Role $role): bool
    {
        return Activity::query()->forSubject($role)->where('event', 'created')->whereNotNull('causer_id')->exists();
    }
}
