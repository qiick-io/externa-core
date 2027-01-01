<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\Auth\RedeemRecoveryCodeAction;
use App\Actions\Auth\RevokePreviousEmailFactorsAction;
use App\Services\Api\ApiKeyOwnerService;
use App\Services\Auth\AccountEmailHistoryService;
use App\Traits\LogsApplicationActivityTrait;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Ai\Concerns\HasConversations;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use RuntimeException;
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
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'oidc_email_at_link', 'is_two_factor_from_previous_email', 'email_change_version', 'is_email_change_pending', 'browser_session_version'])]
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
        'oidc_email_at_link' => null,
        'email_change_version' => null,
        'is_email_change_pending' => false,
        'is_two_factor_from_previous_email' => false,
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
            ->logExcept(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'oidc_email_at_link', 'browser_session_version']);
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
            'is_two_factor_from_previous_email' => 'boolean',
            'is_email_change_pending' => 'boolean',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (User $user): void {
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

    /**
     * Lock the current ownership state while writing a different address.
     *
     * @param  Builder<static>  $query
     */
    protected function performUpdate(Builder $query): bool
    {
        if (! $this->isDirty('email')) {
            return parent::performUpdate($query);
        }

        $changes = $this->getDirty();

        return $this->getConnection()->transaction(function () use ($query, $changes): bool {
            $current = $this->newQueryWithoutScopes()->whereKey($this->getKey())->lockForUpdate()->first();
            if ($current === null) {
                return false;
            }

            // The caller may have loaded the account before an identity was linked.
            $this->setRawAttributes($current->getAttributes(), true);
            $this->setRawAttributes(array_replace($this->getAttributes(), $changes));

            if (! self::isSameMailbox($this->email, $current->email)) {
                if (! self::isSameMailbox($current->oidc_email_at_link, $this->email)) {
                    $this->oidc_sub = null;
                    $this->oidc_email_at_link = null;
                }

                $this->is_sso_auto_link_allowed = false;
                $this->email_verified_at = null;
                $this->email_change_version = (string) Str::uuid();
                $this->is_email_change_pending = true;
            }

            return parent::performUpdate($query);
        }, 3);
    }

    /** Compare mailbox identities independently of case and storage padding. */
    public static function isSameMailbox(?string $first, string $second): bool
    {
        return $first !== null && mb_strtolower(trim($first)) === mb_strtolower(trim($second));
    }

    /** Fortify calls this after accepting a recovery code for the sign-in challenge. */
    public function replaceRecoveryCode(#[\SensitiveParameter] string $code): void
    {
        app(RedeemRecoveryCodeAction::class)->execute($this, $code);
    }

    /**
     * Signed mailbox verification establishes ownership and removes stale links.
     */
    public function markEmailAsVerified(): bool
    {
        return $this->getConnection()->transaction(function (): bool {
            $current = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->first();

            if ($current === null || ! $current->is_active || $current->email !== $this->email
                || $current->email_change_version !== $this->email_change_version || $current->hasVerifiedEmail()) {
                return false;
            }

            // A reset link issued before separate mailbox verification must not become usable later.
            Password::broker(config('fortify.passwords'))->deleteToken($current);
            app(AccountEmailHistoryService::class)->forgetStaleSsoLink($current);
            app(RevokePreviousEmailFactorsAction::class)->execute($current);
            if (! $current->forceFill([
                'email_verified_at' => $current->freshTimestamp(),
            ])->save()) {
                throw new RuntimeException('Unable to record mailbox ownership.');
            }

            $this->refresh();

            return true;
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
