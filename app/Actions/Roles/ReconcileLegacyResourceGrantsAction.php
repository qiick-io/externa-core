<?php

declare(strict_types=1);

namespace App\Actions\Roles;

use App\Actions\ApiKeys\ImportSpatieFallbackGrantsAction;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\LegacyAclStagingService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Database\Connection;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Resources\WriteResourceGrantAction;
use RuntimeException;
use stdClass;

/** Reconciles the reserved import sources while the activation command holds the writer fence. */
final readonly class ReconcileLegacyResourceGrantsAction
{
    public const string SUPERSEDED = 'activation-acl-superseded';

    public function __construct(
        private ImportRoleResourceGrantsAction $roles,
        private ImportSpatieFallbackGrantsAction $fallbacks,
        private LegacyAclStagingService $staging,
        private ResourceGrantImportContextService $context,
        private WriteResourceGrantAction $grants,
    ) {}

    /** @return array{created: int, retired: int} */
    public function execute(Connection $database): array
    {
        $digest = $this->staging->fingerprint($database);
        $changes = ['created' => 0, 'retired' => 0];

        $this->context->run(Organisation::DEFAULT_ID, function () use ($database, &$changes): void {
            $roleArms = $database->table('resource_grants')->where('organisation_id', Organisation::DEFAULT_ID)
                ->whereIn('source', [ExternaResourceRegistryService::COLLECTION_ROLE_SOURCE, ExternaResourceRegistryService::FILE_ROLE_SOURCE])
                ->orderBy('source_revision')->get()->keyBy(fn (stdClass $row): string => $this->identity($row->source, $row->source_public_id, $row->source_slot));

            $this->roles->execute(function (ResourceGrantData $desired) use ($roleArms, &$changes): void {
                $identity = $this->identity($desired->source, (string) $desired->sourcePublicId, (int) $desired->sourceSlot);
                $previous = $roleArms->pull($identity);

                if ($previous instanceof stdClass) {
                    if ($previous->revoked_at !== null && $previous->revocation_reason !== self::SUPERSEDED) {
                        return;
                    }

                    if ($previous->revoked_at === null && $this->matches($previous, $desired)) {
                        return;
                    }

                    $changes['retired'] += $this->retire($previous);
                }

                $this->create($desired, (int) $desired->sourceSlot, 1 + (int) ($previous->source_revision ?? 0));
                $changes['created']++;
            });

            foreach ($roleArms as $previous) {
                $changes['retired'] += $this->retire($previous);
            }

            $source = ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE;
            $fallbackArms = $database->table('resource_grants')->where('organisation_id', Organisation::DEFAULT_ID)
                ->where('source', $source)->orderBy('id')->get()->groupBy('source_public_id');

            foreach ($fallbackArms as $keyId => $previousGrants) {
                $key = ApiKey::query()->where('uuid', $keyId)->first();
                $active = $previousGrants->whereNull('revoked_at');
                $nextSlot = 1 + (int) $previousGrants->max('source_slot');

                if ($key !== null) {
                    foreach ($this->fallbacks->derive($database, $key) as $desired) {
                        $wasExplicitlyRevoked = $previousGrants->contains(fn (stdClass $row): bool => $row->revoked_at !== null
                            && $row->revocation_reason !== self::SUPERSEDED && $row->scope_public_id === $desired->scope->publicId
                            && $row->action_key === $desired->actionKey);

                        if ($wasExplicitlyRevoked) {
                            continue;
                        }

                        $unchanged = $active->search(fn (stdClass $row): bool => $this->matches($row, $desired));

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

    private function identity(string $source, string $sourceId, int $slot): string
    {
        return $source.'/'.$sourceId.'/'.$slot;
    }

    private function matches(stdClass $previous, ResourceGrantData $desired): bool
    {
        return $previous->subject_kind === $desired->subjectKind->value
            && (string) $previous->{$desired->subjectKind->column()} === (string) $desired->subject
            && $previous->effect === $desired->effect->value
            && $previous->resource_type === $desired->resourceType
            && $previous->scope_kind === $desired->scope->kind
            && $previous->scope_public_id === $desired->scope->publicId
            && $previous->action_key === $desired->actionKey
            && json_decode($previous->constraints, true, flags: JSON_THROW_ON_ERROR) == $desired->constraints;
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

    private function retire(stdClass $previous): int
    {
        if ($previous->revoked_at !== null) {
            return 0;
        }

        if (! $this->grants->revoke($previous->public_id, $previous->organisation_id, self::SUPERSEDED)) {
            throw new RuntimeException('A grant changed during activation.');
        }

        return 1;
    }
}
