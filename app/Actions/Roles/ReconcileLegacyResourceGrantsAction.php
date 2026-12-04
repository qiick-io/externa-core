<?php

declare(strict_types=1);

namespace App\Actions\Roles;

use App\Models\ApiKey;
use App\Models\Organisation;
use App\Services\Api\LegacyApiKeyCollectionGrantsService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\LegacyAclStagingService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Database\Connection;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceGrantInventoryData;
use Qiick\Access\Resources\ResourceGrantInventoryService;
use Qiick\Access\Resources\WriteResourceGrantAction;
use RuntimeException;

/** Reconciles the reserved import sources while the activation command holds the writer fence. */
final readonly class ReconcileLegacyResourceGrantsAction
{
    public const string SUPERSEDED = 'activation-acl-superseded';

    public function __construct(
        private ImportRoleResourceGrantsAction $roles,
        private LegacyApiKeyCollectionGrantsService $fallbacks,
        private LegacyAclStagingService $staging,
        private ResourceGrantImportContextService $context,
        private WriteResourceGrantAction $grants,
        private ResourceGrantInventoryService $inventory,
    ) {}

    /** @return array{created: int, retired: int} */
    public function execute(Connection $database): array
    {
        $digest = $this->staging->fingerprint($database);
        $changes = ['created' => 0, 'retired' => 0];

        $this->context->run(Organisation::DEFAULT_ID, function () use (&$changes): void {
            $roleSources = [ExternaResourceRegistryService::COLLECTION_ROLE_SOURCE, ExternaResourceRegistryService::FILE_ROLE_SOURCE];
            $roleArms = $this->inventory->forSource($roleSources[0])->concat($this->inventory->forSource($roleSources[1]))
                ->where('grant.organisationId', Organisation::DEFAULT_ID)->sortBy('grant.sourceRevision')
                ->keyBy(fn (ResourceGrantInventoryData $arm): string => $this->identity($arm->grant));
            $roleSlots = [];

            foreach ($roleSources as $source) {
                $roleSlots[$source] = $this->inventory->sourceSlots($source);
            }

            $this->roles->execute(function (ResourceGrantData $desired) use ($roleArms, $roleSlots, &$changes): void {
                $previous = $roleArms->pull($this->identity($desired));
                $revision = $roleSlots[$desired->source][$desired->sourcePublicId][$desired->sourceSlot] ?? 0;

                if ($revision !== ($previous?->grant->sourceRevision ?? 0)) {
                    throw new RuntimeException('The latest role grant revision is missing from inventory.');
                }

                if ($previous !== null) {
                    if ($previous->revokedAt !== null && $previous->revocationReason !== self::SUPERSEDED) {
                        return;
                    }

                    if ($previous->revokedAt === null && $this->matches($previous->grant, $desired)) {
                        return;
                    }

                    $changes['retired'] += $this->retire($previous);
                }

                $this->create($desired, (int) $desired->sourceSlot, $revision + 1);
                $changes['created']++;
            });

            foreach ($roleArms as $previous) {
                $changes['retired'] += $this->retire($previous);
            }

            $source = ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE;
            $fallbackArms = $this->inventory->forSource($source)->where('grant.organisationId', Organisation::DEFAULT_ID)->groupBy('grant.sourcePublicId');
            $fallbackSlots = $this->inventory->sourceSlots($source);

            foreach ($fallbackArms as $keyId => $previousGrants) {
                $slots = $fallbackSlots[$keyId] ?? [];
                $retainedSlots = $previousGrants->sortBy('grant.sourceRevision')->pluck('grant.sourceRevision', 'grant.sourceSlot')->all();

                if ($slots === [] || array_diff_assoc($slots, $retainedSlots) !== []) {
                    throw new RuntimeException('A fallback grant revision is missing from inventory.');
                }

                $key = ApiKey::query()->where('uuid', $keyId)->first();
                $active = $previousGrants->whereNull('revokedAt');
                $nextSlot = 1 + max(array_keys($slots));

                if ($key !== null) {
                    foreach ($this->fallbacks->deriveFallbackArms($key) as $desired) {
                        $wasExplicitlyRevoked = $previousGrants->contains(fn (ResourceGrantInventoryData $arm): bool => $arm->revokedAt !== null
                            && $arm->revocationReason !== self::SUPERSEDED && $arm->grant->scope->publicId === $desired->scope->publicId
                            && $arm->grant->actionKey === $desired->actionKey);

                        if ($wasExplicitlyRevoked) {
                            continue;
                        }

                        $unchanged = $active->search(fn (ResourceGrantInventoryData $arm): bool => $this->matches($arm->grant, $desired));

                        if ($unchanged !== false) {
                            $active->forget($unchanged);

                            continue;
                        }

                        // A key's original ordinal came from row order. Never reuse it for a different arm.
                        $this->create($desired, $nextSlot++, 1);
                        $changes['created']++;
                    }
                }

                foreach ($active as $previous) {
                    $changes['retired'] += $this->retire($previous);
                }
            }
        }, isReconciliation: true);

        if (! hash_equals($digest, $this->staging->fingerprint($database))) {
            throw new RuntimeException('Legacy ACLs changed during grant derivation.');
        }

        $database->table('access_rollout_state')->where('id', 1)->update(['staged_acl_digest' => $digest]);

        return $changes;
    }

    private function identity(ResourceGrantData $grant): string
    {
        return $grant->source.'/'.$grant->sourcePublicId.'/'.$grant->sourceSlot;
    }

    private function matches(ResourceGrantData $previous, ResourceGrantData $desired): bool
    {
        return $previous->subjectKind === $desired->subjectKind
            && $previous->subject === $desired->subject
            && $previous->effect === $desired->effect
            && $previous->resourceType === $desired->resourceType
            && $previous->scope == $desired->scope
            && $previous->actionKey === $desired->actionKey
            && $previous->bundleVersion === $desired->bundleVersion
            && $previous->constraints == $desired->constraints;
    }

    private function create(ResourceGrantData $desired, int $slot, int $revision): void
    {
        $publicId = $this->grants->create(new ResourceGrantData(
            $desired->subjectKind, $desired->subject, $desired->organisationId, $desired->resourceType,
            $desired->scope, $desired->actionKey, $desired->effect, $desired->constraints,
            source: $desired->source, sourcePublicId: $desired->sourcePublicId, sourceSlot: $slot, sourceRevision: $revision,
        ), isProvisioning: true);

        if ($publicId === null) {
            throw new RuntimeException('The expected grant revision was already retired.');
        }
    }

    private function retire(ResourceGrantInventoryData $previous): int
    {
        if ($previous->revokedAt !== null) {
            return 0;
        }

        if (! $this->grants->revoke($previous->publicId, $previous->grant->organisationId, self::SUPERSEDED)) {
            throw new RuntimeException('A grant changed during activation.');
        }

        return 1;
    }
}
