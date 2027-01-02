<?php

declare(strict_types=1);

namespace App\Services\Api;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Backfills owners using the tables and morph discriminator in the released schema. */
final class ApiKeyOwnerService
{
    private const int BACKFILL_BATCH_SIZE = 500;

    /**
     * Lowest-id active user with super-admin, else admin (direct Spatie role).
     */
    public function firstAdminUserId(): ?int
    {
        foreach (['super-admin', 'admin'] as $roleName) {
            $id = DB::table('users')
                ->join('model_has_roles', function ($join): void {
                    $join->on('users.id', '=', 'model_has_roles.model_id')
                        ->where('model_has_roles.model_type', '=', 'App\\Models\\User');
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
     * A key created by a deactivated user moves to an active admin so it remains usable.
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
        // Keys that stay ownerless keep matching whereNull('owner_id'), so page by id rather than offset.
        $keys = DB::table('api_keys')
            ->whereNull('owner_id')
            ->select(['id', 'created_by'])
            ->lazyById(self::BACKFILL_BATCH_SIZE);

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
