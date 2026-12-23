<?php

namespace App\Models;

use App\Services\Api\ApiKeyOwnerService;
use App\Traits\LogsApplicationActivityTrait;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Concerns\HasConversations;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Traits\HasRoles;

#[Fillable([
    'is_active',
    'first_name',
    'last_name',
    'username',
    'email',
    'oidc_sub',
    'phone',
    'locale',
    'timezone',
    'last_login_at',
    'last_login_ip',
    'password',
])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
/**
 * Authenticated application user with roles, groups, soft deletes, and AI conversations.
 */
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasConversations, HasFactory, HasRoles, LogsApplicationActivityTrait, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable;

    /**
     * The column defaults a freshly created user does not read back from the
     * database (same values as the users migrations): strict models throw on a
     * missing attribute.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'last_name' => null,
        'username' => null,
        'oidc_sub' => null,
        'email_verified_at' => null,
        'phone' => null,
        'locale' => 'en',
        'timezone' => 'UTC',
        'last_login_at' => null,
        'last_login_ip' => null,
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => null,
        'two_factor_confirmed_at' => null,
    ];

    /**
     * Activity log options excluding sensitive credential fields.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()
            ->logExcept(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token']);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_sso_auto_link_allowed' => 'boolean',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (User $user): void {
            // The administrator established the original email address only.
            if ($user->isDirty('email') && $user->getRawOriginal('is_sso_auto_link_allowed')) {
                $user->is_sso_auto_link_allowed = false;
            }

            if ($user->isDirty('password') || ($user->isDirty('is_active') && ! $user->is_active)) {
                $user->setRememberToken(Str::random(60));
            }
        });

        static::updated(function (User $user): void {
            if ($user->wasChanged('password') || ($user->wasChanged('is_active') && ! $user->is_active)) {
                $user->deleteOtherDatabaseSessions();
            }

            if ($user->wasChanged('is_active') && $user->is_active === false) {
                app(ApiKeyOwnerService::class)->revokeForOwner($user, 'deactivated');
            }
        });

        static::deleted(function (User $user): void {
            app(ApiKeyOwnerService::class)->revokeForOwner($user, 'deleted');
        });

        // Before row removal: owner_id is nullOnDelete, so revoke must run first.
        static::forceDeleting(function (User $user): void {
            app(ApiKeyOwnerService::class)->revokeForOwner($user, 'deleted');
        });
    }

    private function deleteOtherDatabaseSessions(): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        $connection = config('session.connection');
        $sessions = DB::connection(is_string($connection) ? $connection : null)
            ->table(config()->string('session.table'))->where('user_id', $this->id);
        if ($this->is_active && request()->hasSession() && request()->user()?->getAuthIdentifier() === $this->id) {
            $sessions->where('id', '!=', request()->session()->getId());
        }

        $sessions->delete();
    }

    /**
     * @return BelongsToMany<UserGroup, $this, UserGroupUser>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(UserGroup::class, 'user_group_user')
            ->using(UserGroupUser::class)
            ->withTimestamps();
    }

    /**
     * @return HasMany<ApiKey, $this>
     */
    public function ownedApiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class, 'owner_id');
    }

    /**
     * Full display name composed from first and last name.
     */
    public function getNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /**
     * Resolve route binding including soft-deleted users.
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->withTrashed()
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }
}
