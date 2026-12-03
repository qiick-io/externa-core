<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Role;
use App\Services\Authorization\ExternaResourceRegistryService;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Resources\WriteResourceGrantAction;
use RuntimeException;

/** Writes one credential's durable scopes, collection limits and role witness as ceiling grants. */
final readonly class WriteApiKeyCeilingAction
{
    public function __construct(private WriteResourceGrantAction $grants) {}

    /** The caller owns the credential transaction and the Access writer lock. */
    public function execute(ApiKey $key, Principal $ceiling): void
    {
        $key->loadMissing('role');
        $role = $key->role;

        if (! $role instanceof Role || $role->name === RoleEnum::SuperAdmin->value) {
            return;
        }

        if ($role->public_id === null || $key->organisation_id === null || $role->organisation_id !== $key->organisation_id
            || $ceiling->organisation_id !== $key->organisation_id) {
            throw new RuntimeException("API key {$key->uuid} has an unresolved credential role.");
        }

        $slot = 0;
        $roleBinding = ['access.role-binding' => ['version' => 1, 'mode' => 'allowlist', 'values' => [$role->public_id]]];

        foreach (CollectionPermissionActionEnum::cases() as $action) {
            if (! $key->allowsCollectionAction($action)) {
                continue;
            }

            foreach ($this->collectionSlugConstraints($key) as $slugConstraint) {
                foreach ([ExternaResourceRegistryService::COLLECTIONS, ExternaResourceRegistryService::ITEMS, ExternaResourceRegistryService::FIELDS] as $resourceType) {
                    $this->writeGrant($key, $ceiling, $resourceType, $action->value, [...$roleBinding, ...$slugConstraint], $slot++);
                }
            }
        }

        foreach ([FilePermissionActionEnum::Read, FilePermissionActionEnum::Create, FilePermissionActionEnum::Update, FilePermissionActionEnum::Delete] as $action) {
            if (! $key->allowsFileAction($action)) {
                continue;
            }

            foreach ($action === FilePermissionActionEnum::Read ? ['read', 'content', 'transform'] : [$action->value] as $fileAction) {
                $this->writeGrant($key, $ceiling, ExternaResourceRegistryService::FILES, $fileAction, $roleBinding, $slot++);
            }
        }
    }

    /** @return iterable<array<string, mixed>> */
    private function collectionSlugConstraints(ApiKey $key): iterable
    {
        if ($key->collection_slugs === null) {
            yield [];

            return;
        }

        $slugs = array_values(array_unique(array_filter(array_map(
            static fn (mixed $slug): string => strtolower(trim((string) $slug)),
            $key->collection_slugs,
        ))));

        sort($slugs);

        foreach (array_chunk($slugs, 64) as $batch) {
            yield ['collection-slug' => ['version' => 1, 'mode' => 'allowlist', 'values' => $batch]];
        }
    }

    /** @param array<string, mixed> $constraints */
    private function writeGrant(ApiKey $key, Principal $ceiling, string $resourceType, string $action, array $constraints, int $slot): void
    {
        $this->grants->create(new ResourceGrantData(
            GrantSubjectEnum::Principal, $ceiling->id, $ceiling->organisation_id, $resourceType, new ResourceScopeData('boundary'), $action, GrantEffectEnum::Allow, $constraints,
            source: ExternaResourceRegistryService::CREDENTIAL_SOURCE, sourcePublicId: $key->uuid, sourceSlot: $slot, sourceRevision: 1,
        ), isProvisioning: true);
    }
}
