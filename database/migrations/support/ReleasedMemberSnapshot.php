<?php

declare(strict_types=1);

namespace Database\Migrations\Support;

use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Read-only view of the user rows used by the initial Access principal backfill.
 * The principal directory reads the authentication identifier and display name.
 *
 * @property string $first_name
 * @property string $last_name
 */
final class ReleasedMemberSnapshot extends Authenticatable
{
    use SoftDeletes;

    protected $table = 'users';

    /** Preserve the display-name fallback used when principals were introduced. */
    public function getNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }
}
