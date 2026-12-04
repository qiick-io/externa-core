<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CollectionPermissionActionEnum;
use App\Traits\HasResourceGrantSourceIdentityTrait;
use Database\Factories\CollectionPermissionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-collection CRUD grant for a role (absence of row = deny).
 *
 * @property int $role_id
 * @property string|null $public_id
 * @property int $collection_id
 * @property string $action
 * @property bool $allowed
 * @property array<string, mixed>|null $rules
 */
class CollectionPermission extends Model
{
    /** @use HasFactory<CollectionPermissionFactory> */
    use HasFactory;

    use HasResourceGrantSourceIdentityTrait;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'role_id',
        'collection_id',
        'action',
        'allowed',
        'rules',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'allowed' => 'boolean',
            'rules' => 'array',
            'action' => CollectionPermissionActionEnum::class,
        ];
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return BelongsTo<Collection, $this>
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }
}
