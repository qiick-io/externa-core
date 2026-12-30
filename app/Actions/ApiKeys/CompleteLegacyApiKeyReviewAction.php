<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Api\LegacyApiKeyReviewService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Principals\Principal;
use RuntimeException;

/** Reclassify only explicitly confirmed shared keys, then record the instance-wide decision. */
final readonly class CompleteLegacyApiKeyReviewAction
{
    public const string SERVICE_PROVENANCE = 'externa-legacy-key-ownership-review';

    public function __construct(
        private LegacyApiKeyReviewService $review,
        private PrincipalDirectoryContract $principals,
        private ResourceGrantImportContextService $context,
        private ReplaceApiKeyCeilingAction $ceilings,
    ) {}

    /** @param list<string> $sharedKeyIds Public UUIDs verified by the operator. */
    public function execute(array $sharedKeyIds, string $operator): int
    {
        $database = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($database);

        return $database->transaction(function () use ($database, $sharedKeyIds, $operator): int {
            AccessAuthorityLockService::acquire($database);
            if ($this->review->isComplete()) {
                if ($sharedKeyIds === []) {
                    return 0;
                }

                throw new RuntimeException('The legacy API key ownership review is already complete.');
            }

            $keys = ApiKey::query()->legacyReviewCandidates()->whereIn('uuid', $sharedKeyIds)->orderBy('id')->get();
            if ($keys->count() !== count($sharedKeyIds)) {
                throw new RuntimeException('A selected UUID is not a legacy API key with a recorded human owner.');
            }

            // Lock all affected accounts first, including unselected owners whose deferral ends.
            // Recovery takes the same user lock before it reads credential rows or writes audit entries.
            $owners = User::query()->whereIn('id', ApiKey::query()->whereNotNull('legacy_review_key_hash')->select('owner_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($keys as $candidate) {
                $key = $candidate->newQuery()->whereKey($candidate->id)->lockForUpdate()->firstOrFail();
                $owner = $owners->get($candidate->owner_id);
                if (! $key->isLegacyReviewCandidate() || ! $key->isActive() || $key->owner_id !== $candidate->owner_id
                    || ! $owner instanceof User || ! $owner->is_active || $owner->email_verified_at === null) {
                    throw new RuntimeException("API key {$key->uuid} no longer has an eligible verified owner.");
                }

                $this->reclassify($key, $owner, $operator);
            }

            ApiKey::query()->whereNotNull('legacy_review_key_hash')->toBase()->update(['legacy_review_key_hash' => null]);
            $this->review->complete();
            if (! $this->review->isComplete()) {
                throw new RuntimeException('Unable to record completion of the legacy API key ownership review.');
            }

            $this->audit('api_key_ownership_review_completed', $operator, ['shared_key_count' => $keys->count()]);

            return $keys->count();
        });
    }

    private function reclassify(ApiKey $key, User $owner, string $operator): void
    {
        if ($key->isLegacyMcpOnly()) {
            throw new RuntimeException("API key {$key->uuid} is MCP-only. Move its integration to OAuth before completing the review.");
        }

        $organisation = $key->organisation_id;
        $root = $key->ownerPrincipal;
        $ceiling = $key->ceilingPrincipal;
        if ($organisation === null || ! $root instanceof Principal || $root->type !== 'user'
            || $root->user_id !== $owner->id || $root->organisation_id !== $organisation || ! $this->principals->isActive($root->id)
            || ! $ceiling instanceof Principal || $ceiling->type !== 'ceiling' || $ceiling->organisation_id !== $organisation
            || $ceiling->deactivated_at !== null || $ceiling->owner_principal_id !== null) {
            throw new RuntimeException("API key {$key->uuid} needs a valid imported human ownership and ceiling before conversion.");
        }

        $arms = DB::table('resource_grants')->where('principal_id', $ceiling->id)->whereNull('revoked_at')
            ->orderBy('id')->lockForUpdate()->get();
        if ($arms->isEmpty()) {
            throw new RuntimeException("API key {$key->uuid} has no imported credential ceiling grants.");
        }

        $terms = DB::table('resource_grant_terms')->whereIn('grant_id', $arms->pluck('id'))
            ->orderBy('grant_id')->orderBy('branch')->orderBy('requirement')->orderBy('position')->lockForUpdate()->get();
        $service = $this->principals->createService('service', $organisation, 'Reviewed API key '.$key->uuid, $root, metadata: [
            'provenance' => self::SERVICE_PROVENANCE,
            'api_key_public_id' => $key->uuid,
        ]);
        $newCeiling = $this->context->run($organisation, fn (): Principal => $this->ceilings->execute($key, $ceiling, $root, array_values($arms->all()), array_values($terms->all())),
            reclassifiedKeyPublicId: $key->uuid);
        $key->newQuery()->whereKey($key->id)->toBase()->increment('ceiling_version', extra: [
            'owner_id' => null,
            'owner_principal_id' => $service->id,
            'ceiling_principal_id' => $newCeiling->id,
            'has_legacy_unverified_owner' => false,
            'legacy_review_key_hash' => null,
        ]);

        $this->audit('api_key_service_owner_confirmed', $operator, [
            'api_key_id' => $key->uuid,
            'previous_owner_public_id' => $owner->public_id,
            'service_principal_id' => $service->id,
            'organisation_id' => $organisation,
        ], $key);
    }

    /** @param array<string, int|string> $properties */
    private function audit(string $event, string $operator, array $properties, ?ApiKey $key = null): void
    {
        $audit = activity('auth')->enableLogging()->causedByAnonymous()->event($event)->withProperties(['operator' => $operator, ...$properties]);
        if ($key !== null) {
            $audit->performedOn($key);
        }

        $entry = $audit->log('Legacy API key ownership reviewed');
        if (! $entry instanceof Model || ! $entry->exists) {
            throw new RuntimeException('The activity log did not record the legacy API key ownership review.');
        }
    }
}
