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
    public function __construct(private ResourceGrantImportContextService $context) {}

    public function authorize(?string $organisationId, string $operation): ?int
    {
        if ($operation === 'provision-create' && $this->context->isProvisioning($organisationId)) {
            return null;
        }

        $replacementManager = $this->context->replacementManager($organisationId);

        if ($operation === 'revoke' && $replacementManager !== null) {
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
        $manager = $this->context->replacementManager(is_string($after['organisation_id'] ?? null) ? $after['organisation_id'] : null);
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
