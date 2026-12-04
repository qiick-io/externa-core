<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\RoleEnum;
use App\Traits\LogsApplicationActivityTrait;
use Database\Factories\RoleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;
use Stringable;

/**
 * Application role with system/assignable flags for CMS API access.
 *
 * @property bool $is_system
 * @property bool $is_assignable
 * @property string|null $public_id
 * @property string|null $organisation_id
 */
class Role extends SpatieRole
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    use LogsApplicationActivityTrait;

    protected static function booted(): void
    {
        static::creating(function (Role $role): void {
            if (! Schema::hasColumn('roles', 'public_id')) {
                return;
            }

            $role->public_id ??= (string) Str::uuid7();

            if ($role->name === RoleEnum::SuperAdmin->value) {
                $role->organisation_id = null;
            } else {
                $teamId = app(PermissionRegistrar::class)->getPermissionsTeamId();
                $role->organisation_id ??= is_string($teamId) ? $teamId : Organisation::DEFAULT_ID;
            }
        });
    }

    /**
     * @return array<string, string|Stringable>
     */
    protected function casts(): array
    {
        return [
            ...parent::casts(),
            'is_system' => 'boolean',
            'is_assignable' => 'boolean',
        ];
    }

    public function isPublic(): bool
    {
        return $this->name === RoleEnum::Public->value;
    }

    public function isLockedSystemRole(): bool
    {
        return (bool) $this->is_system || $this->isPublic();
    }

    /**
     * @return HasMany<CollectionPermission, $this>
     */
    public function collectionPermissions(): HasMany
    {
        return $this->hasMany(CollectionPermission::class);
    }

    /**
     * @return HasMany<FilePermission, $this>
     */
    public function filePermissions(): HasMany
    {
        return $this->hasMany(FilePermission::class);
    }

    /**
     * @return HasMany<ApiKey, $this>
     */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }
}
