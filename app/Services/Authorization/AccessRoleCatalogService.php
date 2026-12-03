<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\RoleEnum;
use Qiick\Access\Contracts\RoleCatalogContract;

/** Supplies the application's reserved instance role to the Access guard. */
final class AccessRoleCatalogService implements RoleCatalogContract
{
    public function superAdminRoleName(): string
    {
        return RoleEnum::SuperAdmin->value;
    }
}
