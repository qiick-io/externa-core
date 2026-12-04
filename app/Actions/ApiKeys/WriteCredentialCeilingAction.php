<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Data\Api\CredentialCeilingData;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Resources\WriteResourceGrantAction;

/** Writes one credential's durable role witness, scopes and collection limits. */
final readonly class WriteCredentialCeilingAction
{
    public function __construct(private WriteResourceGrantAction $grants) {}

    /** The caller owns the credential transaction and the Access writer lock. */
    public function execute(CredentialCeilingData $credential, Principal $ceiling): void
    {
        $slot = 0;
        $roleBinding = ['access.role-binding' => ['version' => 1, 'mode' => 'allowlist', 'values' => [$credential->rolePublicId]]];

        foreach ($credential->collectionActions as $action) {
            foreach ($this->collectionSlugConstraints($credential) as $slugConstraint) {
                foreach (['collections', 'collection-items', 'collection-item-fields'] as $resourceType) {
                    $this->writeGrant($credential, $ceiling, $resourceType, $action, [...$roleBinding, ...$slugConstraint], $slot++);
                }
            }
        }

        foreach ($credential->fileActions as $action) {
            foreach ($action === 'read' ? ['read', 'content', 'transform'] : [$action] as $fileAction) {
                $this->writeGrant($credential, $ceiling, 'files', $fileAction, $roleBinding, $slot++);
            }
        }
    }

    /** @return iterable<array<string, mixed>> */
    private function collectionSlugConstraints(CredentialCeilingData $credential): iterable
    {
        if ($credential->collectionSlugs === null) {
            yield [];

            return;
        }

        $slugs = array_values(array_unique(array_filter(array_map(
            static fn (mixed $slug): string => strtolower(trim((string) $slug)),
            $credential->collectionSlugs,
        ))));

        sort($slugs);

        foreach (array_chunk($slugs, 64) as $batch) {
            yield ['collection-slug' => ['version' => 1, 'mode' => 'allowlist', 'values' => $batch]];
        }
    }

    /** @param array<string, mixed> $constraints */
    private function writeGrant(CredentialCeilingData $credential, Principal $ceiling, string $resourceType, string $action, array $constraints, int $slot): void
    {
        $this->grants->create(new ResourceGrantData(
            GrantSubjectEnum::Principal, $ceiling->id, $ceiling->organisation_id, $resourceType, new ResourceScopeData('boundary'), $action, GrantEffectEnum::Allow, $constraints,
            source: 'externa-api-key', sourcePublicId: $credential->keyPublicId, sourceSlot: $slot, sourceRevision: 1,
        ), isProvisioning: true);
    }
}
