<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\RoleEnum;
use App\Http\Middleware\ResolveApiAccessMiddleware;
use App\Models\ApiKey;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Owner binding helpers: revoke on owner lifecycle, admin fallback for backfill.
 */
class ApiKeyOwnerService
{
    /**
     * Revoke every active key owned by the user and log an activity entry per key.
     *
     * @return int Number of keys revoked
     */
    public function revokeForOwner(User $owner, string $reason): int
    {
        $keys = ApiKey::query()
            ->where('owner_id', $owner->id)
            ->whereNull('revoked_at')
            ->get();

        $count = 0;
        foreach ($keys as $key) {
            $key->forceFill(['revoked_at' => now()])->save();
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

        return $count;
    }

    /**
     * Revoke the recovering person's own keys, each with an enforced audit entry. Until the legacy
     * ownership review is complete, keys from before 1.5.0 that still use the secret recorded at
     * upgrade stay active, because 1.4 assigned shared keys to a person without recording it.
     *
     * The caller locks the user row and owns the transaction.
     *
     * @return int Number of active legacy keys deferred until the ownership review
     */
    public function revokeForRecovery(User $owner, string $reason, ?User $actor): int
    {
        $keys = ApiKey::query()
            ->where('owner_id', $owner->id)
            ->whereNull('revoked_at')
            ->lockForUpdate()
            ->get();

        $deferred = 0;
        foreach ($keys as $key) {
            if ($key->isLegacyReviewCandidate() && ! $key->isExpired()) {
                $deferred++;

                continue;
            }

            if (! $key->forceFill(['revoked_at' => now()])->save()) {
                throw new RuntimeException('Unable to revoke an API key owned by the account.');
            }

            $audit = activity('api')->enableLogging();
            $actor === null ? $audit->causedByAnonymous() : $audit->causedBy($actor);
            $entry = $audit->performedOn($key)
                ->withProperties(['api_key_id' => $key->uuid, 'reason' => $reason, 'owner_id' => $owner->id])
                ->event('api_key_revoked')
                ->log('API key revoked because owner '.$reason);

            if (! $entry instanceof Model || ! $entry->exists) {
                throw new RuntimeException('The activity log did not record the API key revocation.');
            }
        }

        if ($deferred > 0) {
            DB::afterCommit(static fn () => Log::warning('Account recovery kept legacy API keys pending the ownership review.', [
                'user_id' => $owner->id,
                'pending_legacy_keys' => $deferred,
            ]));
        }

        return $deferred;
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
