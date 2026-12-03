<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\CollectionPermissionActionEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/** Keeps the legacy view within live grants after cutover and retains explicit revocations before it. */
final class ResourceGrantRollbackService
{
    private const string INTERSECTION_ATTRIBUTE = 'externa.requiresResourceIntersection';

    private bool $hasRolloutSchema = false;

    public function requiresIntersection(): bool
    {
        if (! $this->hasRolloutSchema()) {
            return false;
        }

        $request = app()->bound('request') ? app(Request::class) : null;
        $knownMode = $request?->attributes->get(self::INTERSECTION_ATTRIBUTE);

        if (is_bool($knownMode)) {
            return $knownMode;
        }

        $epoch = DB::table('access_rollout_state')->useWritePdo()->where('id', 1)->value('cutover_epoch');
        $shouldIntersect = $epoch === null || (int) $epoch !== 0;
        $request?->attributes->set(self::INTERSECTION_ATTRIBUTE, $shouldIntersect);

        return $shouldIntersect;
    }

    /** @param array<array-key, mixed> $grant The original grant while the package's writer lock is held. */
    public function recordDenial(Connection $database, array $grant): void
    {
        if ($database->transactionLevel() === 0 || ! is_string($grant['public_id'] ?? null)) {
            throw new LogicException('A grant denial must be mirrored inside the grant transaction.');
        }

        $grantReference = $database->table('resource_grants')->useWritePdo()->where('public_id', $grant['public_id'])
            ->first(['organisation_id', 'source', 'source_public_id', 'scope_public_id', 'action_key']);

        if ($grantReference === null) {
            throw new LogicException('The grant must still exist when recording its rollback denial.');
        }

        $database->table('access_rollback_denials')->insertOrIgnore([
            'grant_public_id' => $grant['public_id'],
            ...((array) $grantReference),
            'recorded_at' => now('UTC'),
        ]);
    }

    public function deniesCredentialCollection(ApiKey $key, Collection $collection, CollectionPermissionActionEnum $action): bool
    {
        $collectionId = $collection->getRawOriginal('public_id');
        $organisationId = $collection->getRawOriginal('organisation_id');

        if (! is_string($collectionId) || ! is_string($organisationId) || ! $this->hasRolloutSchema()) {
            return false;
        }

        return DB::table('access_rollback_denials')->useWritePdo()
            ->where('source', ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE)
            ->where('source_public_id', $key->uuid)->where('organisation_id', $organisationId)
            ->where('scope_public_id', $collectionId)->where('action_key', $action->value)->exists();
    }

    private function hasRolloutSchema(): bool
    {
        if (! $this->hasRolloutSchema) {
            $this->hasRolloutSchema = Schema::hasTable('access_rollout_state');
        }

        return $this->hasRolloutSchema;
    }
}
