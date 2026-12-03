<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FilePermissionActionEnum;
use App\Traits\HasResourceGrantSourceIdentityTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Global file CRUD grant for a role (absence of row = deny).
 *
 * @property int $role_id
 * @property string|null $public_id
 * @property string $action
 * @property bool $allowed
 */
class FilePermission extends Model
{
    use HasResourceGrantSourceIdentityTrait;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'role_id',
        'action',
        'allowed',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'allowed' => 'boolean',
            'action' => FilePermissionActionEnum::class,
        ];
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
