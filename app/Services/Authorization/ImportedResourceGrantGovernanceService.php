<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use Illuminate\Database\Connection;
use LogicException;
use Qiick\Access\Contracts\ResourceGrantGovernanceContract;
use Qiick\Access\Data\ResourceGrantData;

/** Audits staging writes and confines provisioning to the credential and role import. */
final readonly class ImportedResourceGrantGovernanceService implements ResourceGrantGovernanceContract
{
    public function __construct(
        private ResourceGrantImportContextService $context,
        private ResourceGrantRollbackService $rollback,
    ) {}

    public function authorize(?string $organisationId, string $operation): ?int
    {
        $compatibilityKey = $this->context->compatibilityRevocation($organisationId);
        if ($operation === 'provision-create' && $compatibilityKey === null && $this->context->isProvisioning($organisationId)) {
            return null;
        }

        $replacementManager = $this->context->replacementManager($organisationId);

        if ($operation === 'revoke' && ($replacementManager !== null || $compatibilityKey !== null || $this->context->reclassifiedKey($organisationId) !== null)) {
            return $replacementManager;
        }

        throw new LogicException('Only a fenced import can provision the staged grants.');
    }

    public function assertDelegable(ResourceGrantData $grant): void
    {
        throw new LogicException('Staged resource grants cannot be delegated.');
    }

    public function record(Connection $database, string $operation, ?array $before, ?array $after): void
    {
        $organisationId = is_string($after['organisation_id'] ?? null) ? $after['organisation_id'] : null;
        $compatibilityKey = $this->context->compatibilityRevocation($organisationId);
        $reclassifiedKey = $this->context->reclassifiedKey($organisationId);
        if ($reclassifiedKey !== null && in_array($operation, ['create', 'revoke'], true)
            && (($after['source'] ?? null) !== ExternaResourceRegistryService::CREDENTIAL_SOURCE || ($after['source_public_id'] ?? null) !== $reclassifiedKey)) {
            throw new LogicException('A reclassification must refer to the selected API key and credential ceiling.');
        }

        if (in_array($operation, ['revoke', 'erase', 'prune'], true) && is_string($before['organisation_id'] ?? null)) {
            $this->rollback->recordDenial($database, $before);
        }

        if ($compatibilityKey !== null) {
            if ($operation !== 'revoke' || ($after['source'] ?? null) !== ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE
                || ($after['source_public_id'] ?? null) !== $compatibilityKey) {
                throw new LogicException('A compatibility revocation must refer to the selected API key and grant source.');
            }

            activity('access')->event('api_key_spatie_fallback_revoked')->withProperties([
                'key_public_id' => $compatibilityKey,
                'grant_public_id' => $after['public_id'],
                'organisation_id' => $organisationId,
            ])->log('Compatibility grant revoked');

            return;
        }

        $manager = $this->context->replacementManager($organisationId);
        $audit = activity('access')->event($manager === null ? 'resource_grant_imported' : 'resource_grant_rebound');

        if ($manager !== null) {
            $audit->causedBy($manager);
        }

        $audit->withProperties([
            'grant_public_id' => $after['public_id'] ?? null,
            'organisation_id' => $after['organisation_id'] ?? null,
            'resource_type' => $after['resource_type'] ?? null,
            'source' => $after['source'] ?? null,
            'operation' => $operation,
        ])->log($manager === null ? 'Resource grant imported' : 'Credential resource grant replaced');
    }
}
