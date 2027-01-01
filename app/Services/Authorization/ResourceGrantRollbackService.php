<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Enums\CollectionPermissionActionEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

/** Keeps the legacy view within live grants after cutover and retains explicit revocations before it. */
final class ResourceGrantRollbackService
{
    private bool $hasRolloutSchema = false;

    private ?bool $httpDecision = null;

    public function requiresIntersection(): bool
    {
        if (! $this->hasRolloutSchema()) {
            return false;
        }

        $epoch = DB::table('access_rollout_state')->useWritePdo()->where('id', 1)->value('cutover_epoch');

        return $epoch === null || (int) $epoch !== 0;
    }

    /**
     * Reuse the primary decision only while a guarded HTTP request is being handled.
     * Queue, scheduler and GraphQL-operation fences use the fresh decision above.
     *
     * @template Result
     *
     * @param  Closure(): Result  $handle
     * @return Result
     */
    public function duringHttpRequest(Closure $handle): mixed
    {
        $previousDecision = $this->httpDecision;
        $this->httpDecision = $this->requiresIntersection();

        try {
            return $handle();
        } finally {
            $this->httpDecision = $previousDecision;
        }
    }

    public function requiresHttpIntersection(): bool
    {
        return $this->httpDecision ?? $this->requiresIntersection();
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

        return $this->credentialDenials($key, $action)->useWritePdo()
            ->where('organisation_id', $organisationId)->where('scope_public_id', $collectionId)->exists();
    }

    /** @param Builder<Collection> $collections */
    public function excludeCredentialCollectionDenials(Builder $collections, ApiKey $key, CollectionPermissionActionEnum $action): void
    {
        if ($this->hasRolloutSchema()) {
            $collections->useWritePdo()->whereNotExists($this->credentialDenials($key, $action)
                ->whereColumn('organisation_id', 'collections.organisation_id')
                ->whereColumn('scope_public_id', 'collections.public_id'));
        }
    }

    private function credentialDenials(ApiKey $key, CollectionPermissionActionEnum $action): QueryBuilder
    {
        return DB::table('access_rollback_denials')
            ->where('source', ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE)
            ->where('source_public_id', $key->uuid)->where('action_key', $action->value);
    }

    private function hasRolloutSchema(): bool
    {
        if (! $this->hasRolloutSchema) {
            $this->hasRolloutSchema = Schema::hasTable('access_rollout_state');
        }

        return $this->hasRolloutSchema;
    }
}
