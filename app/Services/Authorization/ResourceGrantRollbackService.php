<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Actions\Roles\ReconcileLegacyResourceGrantsAction;
use App\Enums\CollectionPermissionActionEnum;
use App\Http\Controllers\Api\V1\CollectionItemController;
use App\Models\ApiKey;
use App\Models\Collection;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Qiick\Access\Resources\ResourceGrantInventoryService;

/** Keeps the legacy view within live grants after cutover and retains explicit revocations before it. */
final class ResourceGrantRollbackService
{
    private bool $hasRolloutSchema = false;

    private ?bool $httpDecision = null;

    private bool $shouldIgnoreSupersededDenials = false;

    public function __construct(private readonly ResourceGrantInventoryService $inventory) {}

    public function requiresIntersection(): bool
    {
        if (! $this->hasRolloutSchema()) {
            return false;
        }

        $epoch = DB::table('access_rollout_state')->useWritePdo()->where('id', 1)->value('cutover_epoch');

        return $epoch === null || (int) $epoch !== 0;
    }

    public function isLiveCollectionRead(): bool
    {
        return config()->boolean('access.resource_grants.enabled')
            && in_array(request()->route()?->getActionName(), [CollectionItemController::class.'@index', CollectionItemController::class.'@show'], true)
            && $this->requiresHttpIntersection()
            && Schema::hasColumn('access_rollout_state', 'is_live')
            && (bool) DB::table('access_rollout_state')->useWritePdo()->where('id', 1)->value('is_live');
    }

    /**
     * Compare the real compatibility reader without applying the epoch's typed intersection.
     *
     * @template Result
     *
     * @param  Closure(): Result  $compare
     * @return Result
     */
    public function duringCompatibilityShadow(Closure $compare, bool $shouldIgnoreSupersededDenials = false): mixed
    {
        $prior = $this->httpDecision;
        $this->httpDecision = false;
        $this->shouldIgnoreSupersededDenials = $shouldIgnoreSupersededDenials;

        try {
            return $compare();
        } finally {
            $this->httpDecision = $prior;
            $this->shouldIgnoreSupersededDenials = false;
        }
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
        if ($database !== DB::connection() || $database->transactionLevel() === 0
            || ! is_string($grant['public_id'] ?? null) || ! is_string($grant['organisation_id'] ?? null)) {
            throw new LogicException('A grant denial must be mirrored inside the grant transaction.');
        }

        // Erasure audit deliberately carries only the public reference and provenance.
        if (! array_key_exists('scope_public_id', $grant)) {
            $snapshot = $this->inventory->find($grant['public_id'], $grant['organisation_id']);

            if ($snapshot === null) {
                throw new LogicException('The grant must still exist when recording its rollback denial.');
            }

            $grant['scope_public_id'] = $snapshot->grant->scope->publicId;
            $grant['action_key'] = $snapshot->grant->actionKey;
        }

        $database->table('access_rollback_denials')->insertOrIgnore([
            'grant_public_id' => $grant['public_id'],
            'organisation_id' => $grant['organisation_id'],
            'source' => $grant['source'],
            'source_public_id' => $grant['source_public_id'],
            'scope_public_id' => $grant['scope_public_id'],
            'action_key' => $grant['action_key'],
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
            ->where('scope_public_id', $collectionId)->where('action_key', $action->value)
            ->when($this->shouldIgnoreSupersededDenials, function (Builder $denials) use ($key, $organisationId): void {
                $superseded = $this->inventory->forSource(ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE, [$key->uuid])
                    ->where('grant.organisationId', $organisationId)->where('revocationReason', ReconcileLegacyResourceGrantsAction::SUPERSEDED)
                    ->pluck('publicId')->all();
                $denials->whereNotIn('grant_public_id', $superseded);
            })->exists();
    }

    private function hasRolloutSchema(): bool
    {
        if (! $this->hasRolloutSchema) {
            $this->hasRolloutSchema = Schema::hasTable('access_rollout_state');
        }

        return $this->hasRolloutSchema;
    }
}
