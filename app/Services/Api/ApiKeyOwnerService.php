<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\RoleEnum;
use App\Http\Middleware\ResolveApiAccessMiddleware;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\Mcp\McpClientCredentialsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Principals\PrincipalDirectory;

/**
 * Owner binding helpers: revoke on owner lifecycle, admin fallback for backfill.
 */
class ApiKeyOwnerService
{
    public function __construct(private readonly PrincipalDirectory $principals) {}

    /**
     * Revoke every active key owned by the user, and every OAuth grant with its tokens, and log
     * an activity entry per key.
     *
     * @return int Number of keys revoked
     */
    public function revokeForOwner(User $owner, string $reason): int
    {
        return (int) DB::transaction(function () use ($owner, $reason): int {
            $keys = ApiKey::query()
                ->where('owner_id', $owner->id)
                ->whereNull('revoked_at')
                ->lockForUpdate()
                ->get();

            $count = 0;

            foreach ($keys as $key) {
                $key->forceFill(['revoked_at' => now()])->save();

                // An OAuth grant (#802) also holds Passport tokens: withdraw them with it.
                if ($key->isOAuthGrant()) {
                    app(McpClientCredentialsService::class)->revokeIssuedCredentials((string) $key->oauth_client_id, $owner->id);
                }

                activity('api')
                    ->performedOn($key)
                    ->causedBy($owner)
                    ->withProperties([
                        'reason' => $reason,
                        'owner_id' => $owner->id,
                    ])
                    ->event('api_key_revoked')
                    ->log('API key revoked because owner '.$reason);

                $count++;
            }

            if (Schema::hasTable('principals')) {
                Principal::query()->where('type', 'user')->where('user_id', $owner->id)->whereNull('deactivated_at')->get()
                    ->each(fn (Principal $principal) => $this->principals->deactivate($principal, DeactivationReasonEnum::Offboarded));
            }

            return $count;
        });
    }

    /** Retire the existing-key exception when verification promotes the human principal. */
    public function promoteVerifiedOwner(User $owner): void
    {
        if ($owner->email_verified_at === null || ! Schema::hasColumn('api_keys', 'has_legacy_unverified_owner')) {
            return;
        }

        ApiKey::query()->where('owner_id', $owner->id)->where('has_legacy_unverified_owner', true)
            ->toBase()->update(['has_legacy_unverified_owner' => false]);
    }

    public function isKeyOnlyOwner(User $owner): bool
    {
        return Schema::hasColumn('api_keys', 'has_legacy_unverified_owner')
            && ApiKey::query()->where('owner_id', $owner->id)->where('has_legacy_unverified_owner', true)->exists();
    }

    /**
     * Lowest-id active user with super-admin, else admin (direct Spatie role).
     */
    public function firstAdminUserId(): ?int
    {
        foreach ([RoleEnum::SuperAdmin->value, RoleEnum::Admin->value] as $roleName) {
            $id = DB::table('users')
                ->join('model_has_roles', function ($join): void {
                    $join->on('users.id', '=', 'model_has_roles.model_id')
                        ->where('model_has_roles.model_type', '=', User::class);
                })
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('roles.name', $roleName)
                ->where('users.is_active', true)
                ->whereNull('users.deleted_at')
                ->orderBy('users.id')
                ->value('users.id');

            if ($id !== null) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * Resolve owner for backfill: created_by when that user is active and not deleted,
     * else the first active admin ({@see firstAdminUserId()}).
     *
     * An inactive owner would make {@see ResolveApiAccessMiddleware}
     * reject the key with 401, so a key created by a deactivated user moves to an admin.
     */
    public function resolveBackfillOwnerId(?int $createdBy): ?int
    {
        if ($createdBy !== null) {
            $isActiveCreator = DB::table('users')
                ->where('id', $createdBy)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists();
            if ($isActiveCreator) {
                return $createdBy;
            }
        }

        return $this->firstAdminUserId();
    }

    /**
     * Backfill null owner_id rows (migration + tests). Returns how many keys updated.
     */
    public function backfillMissingOwners(): int
    {
        $adminId = $this->firstAdminUserId();
        if ($adminId === null) {
            Log::warning('api_keys.owner_id backfill: no admin user found; keys without created_by stay ownerless.');
        }

        $updated = 0;
        $keys = DB::table('api_keys')
            ->whereNull('owner_id')
            ->select(['id', 'created_by'])
            ->orderBy('id')
            ->get();

        foreach ($keys as $key) {
            $ownerId = $this->resolveBackfillOwnerId(
                $key->created_by !== null ? (int) $key->created_by : null,
            );
            if ($ownerId === null) {
                continue;
            }
            DB::table('api_keys')->where('id', $key->id)->update(['owner_id' => $ownerId]);
            $updated++;
        }

        return $updated;
    }
}
