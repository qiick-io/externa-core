<?php

declare(strict_types=1);

namespace App\Actions\Roles;

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Role;
use App\Services\Authorization\BuiltInRoleService;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Registers application permissions and grants new ones to the existing built-in admin role. */
final readonly class SyncPermissionsAction
{
    public function __construct(private BuiltInRoleService $builtInRoles) {}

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

        if ($admin === null || $this->builtInRoles->isCreatedByPerson($admin)) {
            return [];
        }

        // Operators may have removed old permissions deliberately.
        $admin->givePermissionTo($createdNames);

        return $createdNames;
    }
}
