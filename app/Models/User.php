<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\Auth\ConfirmSsoEmailOwnershipAction;
use App\Actions\Auth\RedeemRecoveryCodeAction;
use App\Actions\DeleteBrowserSessionsAction;
use App\Services\Api\ApiKeyOwnerLifecycleService;
use App\Services\Api\UserRelationColumnService;
use App\Services\Auth\OidcEmailOwnershipService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Users\UserIdentifierDatesService;
use App\Traits\LogsApplicationActivityTrait;
use App\Traits\NormalisesUserEmailTrait;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Ai\Concerns\HasConversations;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Oidc\Models\UserIdentity;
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
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'email_change_version', 'is_email_change_pending', 'is_two_factor_from_previous_email', 'email_ownership_verified_at', 'is_email_verification_exempt', 'is_password_set_by_email_reset', 'is_passkey_sign_in_suspended', 'browser_session_version', 'email_set_at', 'username_set_at', 'organisations'])]
/**
 * Authenticated application user with roles, groups, soft deletes, and AI conversations.
 *
 * `public_id` is the UUID v7 exposed outside the database (REST MiniUser, GraphQL); the
 * primary key stays bigint and admin/Inertia routes may keep using it (#827).
 *
 * @property string $public_id
 * @property CarbonInterface|null $email_set_at since when the account has its email
 * @property CarbonInterface|null $username_set_at since when the account has its username
 */
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasConversations, HasFactory, HasRoles, HasUuids, LogsApplicationActivityTrait, NormalisesUserEmailTrait, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable;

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
        'email_change_version' => null,
        'is_email_change_pending' => false,
        'is_two_factor_from_previous_email' => false,
        'is_sso_auto_link_allowed' => false,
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
     * Only `public_id` is a generated UUID; the primary key stays an auto-increment id.
     *
     * Empty during the deploy window before the column exists so HasUuids does not write it.
     * Temporary until v2 removes the deploy-window fallback.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        if (! app(UserRelationColumnService::class)->hasPublicIdColumn()) {
            return [];
        }

        return ['public_id'];
    }

    /**
     * Activity log options excluding sensitive credential fields.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()
            ->logExcept([
                'password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token',
                'browser_session_version', 'is_password_set_by_email_reset', 'is_email_verification_exempt', 'email_ownership_verified_at', 'is_passkey_sign_in_suspended',
                'email_set_at', 'username_set_at',
            ]);
    }

    /**
     * Temporary until v2: if a restored backup dropped `public_id` after the request memoised it,
     * sync the probe from Schema and insert without the UUID column.
     *
     * Prefer a pre-insert Schema sync over catch-and-retry: PostgreSQL aborts the transaction on
     * the failed INSERT, so a retry in the same transaction would raise 25P02.
     *
     * @param  Builder<static>  $query
     */
    protected function performInsert(Builder $query): bool
    {
        $columns = app(UserRelationColumnService::class);
        $columns->forgetPublicIdColumnCache();

        if (! $columns->hasPublicIdColumn()) {
            unset($this->attributes['public_id']);
        }

        return parent::performInsert($query);
    }

    /**
     * A new user joins the current organisation, before any "created" listener asks for it.
     *
     * @param  Builder<static>  $query
     * @param  array<string, mixed>  $attributes
     */
    protected function insertAndSetId(Builder $query, $attributes): bool
    {
        return $this->getConnection()->transaction(function () use ($query, $attributes): bool {
            $isRefreshed = parent::insertAndSetId($query, $attributes);

            $this->organisations()->attach(app(TeamContextContract::class)->currentId() ?? Organisation::DEFAULT_ID);

            return $isRefreshed;
        });
    }

    /** @return BelongsToMany<Organisation, $this> */
    public function organisations(): BelongsToMany
    {
        return $this->belongsToMany(Organisation::class)->withTimestamps()->orderByPivot('id');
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
            'is_email_change_pending' => 'boolean',
            'is_two_factor_from_previous_email' => 'boolean',
            'email_verified_at' => 'datetime',
            'email_set_at' => 'datetime',
            'username_set_at' => 'datetime',
            'email_ownership_verified_at' => 'datetime',
            'is_email_verification_exempt' => 'boolean',
            'is_password_set_by_email_reset' => 'boolean',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /**
     * Commit the address change and removal of its old SSO links together.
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

            $this->setRawAttributes($current->getAttributes(), true);
            $this->setRawAttributes(array_replace($this->getAttributes(), $changes));

            $hasEmailChanged = self::normaliseEmail($current->email) !== self::normaliseEmail($this->email);
            if ($hasEmailChanged) {
                $this->clearUnconfirmedTwoFactor();
                $this->forceFill([
                    'email_verified_at' => null,
                    'email_ownership_verified_at' => null,
                    'is_password_set_by_email_reset' => false,
                    'is_sso_auto_link_allowed' => false,
                    'oidc_sub' => null,
                    'email_change_version' => (string) Str::uuid(),
                    'is_email_change_pending' => true,
                    'is_two_factor_from_previous_email' => $current->hasEnabledTwoFactorAuthentication(),
                ]);
            }

            $isSaved = parent::performUpdate($query);
            if ($isSaved && $hasEmailChanged) {
                app(OidcEmailOwnershipService::class)->revokeStaleLinks($this, $current->email);
            }

            return $isSaved;
        }, 3);
    }

    /**
     * @return HasMany<UserIdentity, $this>
     */
    public function ssoIdentities(): HasMany
    {
        return $this->hasMany(UserIdentity::class);
    }

    public function hasVerifiedEmail(): bool
    {
        return $this->email_verified_at !== null && isset($this->getAttributes()['email_ownership_verified_at']);
    }

    public function canSignInWithPasskey(): bool
    {
        return ! $this->getRawOriginal('is_passkey_sign_in_suspended');
    }

    public function canAccessWithoutEmailVerification(): bool
    {
        return (bool) $this->getRawOriginal('is_email_verification_exempt');
    }

    /**
     * Fortify calls this after accepting the signed mailbox verification.
     */
    public function markEmailAsVerified(): bool
    {
        return app(ConfirmSsoEmailOwnershipAction::class)->execute($this);
    }

    /** The operator can retire earlier factors after independently confirming the mailbox. */
    public function markEmailAsVerifiedByOperator(): bool
    {
        return app(ConfirmSsoEmailOwnershipAction::class)->execute($this, isOperatorVerification: true);
    }

    /** Fortify calls this after accepting a recovery code for the sign-in challenge. */
    public function replaceRecoveryCode(#[\SensitiveParameter] string $code): void
    {
        app(RedeemRecoveryCodeAction::class)->execute($this, $code);
    }

    public function clearUnconfirmedTwoFactor(): void
    {
        if ($this->two_factor_confirmed_at === null) {
            $this->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
            ]);
        }
    }

    protected static function booted(): void
    {
        // The membership row goes with the user, and the "deleted" log entry still needs its organisation.
        static::deleting(static function (User $user): void {
            app(OrganisationScopeService::class)->organisation($user);
        });

        // Saved with the value itself: somebody else may have used the same email or username before.
        // Left to the database until it dates every change itself: a date it cannot keep would go stale.
        static::saving(function (User $user): void {
            if (! $user->isDirty(['email', 'username']) || ! app(UserIdentifierDatesService::class)->isKept()) {
                return;
            }

            foreach (['email', 'username'] as $field) {
                if (! $user->exists || $user->isDirty($field)) {
                    $user->setAttribute("{$field}_set_at", $user->getAttribute($field) === null ? null : now('UTC'));
                }
            }
        });

        static::updating(function (User $user): void {
            if ($user->isDirty('two_factor_secret')) {
                $user->is_two_factor_from_previous_email = false;
            }

            if ($user->isDirty('email_verified_at') && $user->email_verified_at === null) {
                $user->email_ownership_verified_at = null;
            }

            if ($user->isDirty('password') && $user->getRawOriginal('is_password_set_by_email_reset')) {
                $user->is_password_set_by_email_reset = false;
            }

            if ($user->isDirty('password') || ($user->isDirty('is_active') && ! $user->is_active)) {
                $user->setRememberToken(Str::random(60));
            }
        });

        static::updated(function (User $user): void {
            $wasDeactivated = $user->wasChanged('is_active') && ! $user->is_active;
            if (config('session.driver') === 'database' && ($wasDeactivated || $user->wasChanged('password'))) {
                $request = request();
                $currentSessionId = ! $wasDeactivated && $request->hasSession() && $request->routeIs('user-password.update')
                    ? $request->session()->getId()
                    : null;

                app(DeleteBrowserSessionsAction::class)->execute($user, $currentSessionId);
            }

            if ($wasDeactivated) {
                app(ApiKeyOwnerLifecycleService::class)->revokeForOwner($user, 'deactivated', Auth::user());
            }

            if ($user->wasChanged('email_verified_at') && $user->email_verified_at !== null) {
                app(ApiKeyOwnerLifecycleService::class)->promoteVerifiedOwner($user);
            }
        });

        static::deleted(function (User $user): void {
            app(ApiKeyOwnerLifecycleService::class)->revokeForOwner($user, 'deleted', Auth::user());
        });

        // Before row removal: owner_id is nullOnDelete, so revoke must run first.
        static::forceDeleting(function (User $user): void {
            app(ApiKeyOwnerLifecycleService::class)->revokeForOwner($user, 'deleted', Auth::user());
        });
    }

    /**
     * @return BelongsToMany<UserGroup, $this, covariant Pivot>
     */
    public function groups(): BelongsToMany
    {
        // The preflight also runs before the membership columns exist.
        if (! config()->boolean('permission.teams') && ! config()->boolean('access.resource_grants.enabled')) {
            return $this->belongsToMany(UserGroup::class, 'user_group_user')->using(UserGroupUser::class)->withTimestamps();
        }

        $groups = UserGroup::groupsFor($this);

        return config()->boolean('access.resource_grants.enabled')
            ? $groups
            : $groups->using(UserGroupUser::class);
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
     * Fleet username shape shared by Profile, Admin and MCP (format only; uniqueness is separate).
     */
    public const string USERNAME_FORMAT_REGEX = '/^[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?$/';

    public const int USERNAME_MIN_LENGTH = 3;

    public const int USERNAME_MAX_LENGTH = 32;

    /**
     * The one canonical form of a username, shared by the model and the request validators.
     */
    public static function normalizeUsername(?string $value): ?string
    {
        $normalized = mb_strtolower(trim($value ?? ''));

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Format rules only (length + regex). Surfaces that also need uniqueness compose these.
     *
     * @return list<string>
     */
    public static function usernameFormatRules(bool $isRequired = false): array
    {
        return [
            $isRequired ? 'required' : 'nullable',
            'string',
            'min:'.self::USERNAME_MIN_LENGTH,
            'max:'.self::USERNAME_MAX_LENGTH,
            'regex:'.self::USERNAME_FORMAT_REGEX,
        ];
    }

    /**
     * Canonicalize usernames when they change. An unchanged legacy value keeps its stored case
     * so editing another field never rewrites `Alice` to `alice` and collide with an existing
     * case-variant row on case-sensitive unique indexes (SQLite / PostgreSQL).
     */
    public function setUsernameAttribute(?string $value): void
    {
        $normalized = self::normalizeUsername($value);
        $current = $this->attributes['username'] ?? null;

        if (
            $normalized !== null
            && is_string($current)
            && self::normalizeUsername($current) === $normalized
        ) {
            return;
        }

        $this->attributes['username'] = $normalized;
    }

    /**
     * Resolve route binding including soft-deleted users.
     *
     * Accepts the bigint primary key (admin / Inertia) or `public_id` when the value is a UUID
     * (public API clients migrating off the integer id).
     *
     * @param  mixed  $value
     * @param  string|null  $field
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        if ($field !== null) {
            return $this->withTrashed()
                ->where($field, $value)
                ->firstOrFail();
        }

        if (is_string($value) && Str::isUuid($value)) {
            return $this->withTrashed()
                ->where('public_id', $value)
                ->firstOrFail();
        }

        if (! is_int($value) && (! is_string($value) || preg_match('/^\s*[+-]?[0-9]+\s*$/D', $value) !== 1)) {
            throw (new ModelNotFoundException)->setModel(static::class);
        }

        return $this->withTrashed()
            ->where($this->getRouteKeyName(), $value)
            ->firstOrFail();
    }
}
