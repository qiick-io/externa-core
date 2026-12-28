<?php

declare(strict_types=1);

namespace App\Actions\Roles;

use App\Actions\Collections\WriteCollectionItemFilterAction;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FileAccessEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\RoleEnum;
use App\Services\Api\CollectionPermissionRuleNormalizationService;
use App\Services\Api\CollectionPermissionSourceService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Database\Migrations\Support\ReleasedAccessDefaults;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Resources\WriteResourceGrantAction;
use RuntimeException;

/** Stages action, item and field grants with one complete role witness per legacy rule. */
final readonly class ImportRoleResourceGrantsAction
{
    public function __construct(
        private WriteResourceGrantAction $grants,
        private WriteCollectionItemFilterAction $itemFilters,
        private CollectionPermissionSourceService $collectionPermissions,
        private CollectionPermissionRuleNormalizationService $normalization,
        private ResourceGrantImportContextService $context,
        private PrincipalDirectoryContract $principals,
    ) {}

    /** The caller fences the released role editor for the duration of the restartable import. */
    public function execute(): void
    {
        $database = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($database);

        $this->context->run(ReleasedAccessDefaults::ORGANISATION_ID, function () use ($database): void {
            $database->transaction(function () use ($database): void {
                AccessAuthorityLockService::acquire($database);
                $this->writeBaselines();
            });

            $rulesByRole = [];
            $database->table('collection_permissions')->where('collection_permissions.allowed', true)
                ->leftJoin('roles', 'roles.id', '=', 'collection_permissions.role_id')
                ->leftJoin('collections', 'collections.id', '=', 'collection_permissions.collection_id')
                ->select('collection_permissions.*', 'roles.name as role_name', 'roles.public_id as role_public_id', 'roles.organisation_id as role_organisation_id',
                    'collections.public_id as collection_public_id', 'collections.organisation_id as collection_organisation_id')
                ->chunkById(100, function ($permissions) use ($database, &$rulesByRole): void {
                    $database->transaction(function () use ($database, $permissions, &$rulesByRole): void {
                        AccessAuthorityLockService::acquire($database);

                        foreach ($permissions as $permission) {
                            $this->writeCollection($permission, $rulesByRole);
                        }
                    });
                }, 'collection_permissions.id', 'id');

            $database->table('file_permissions')->where('file_permissions.allowed', true)
                ->leftJoin('roles', 'roles.id', '=', 'file_permissions.role_id')
                ->select('file_permissions.*', 'roles.name as role_name', 'roles.public_id as role_public_id', 'roles.organisation_id as role_organisation_id')
                ->chunkById(100, function ($permissions) use ($database): void {
                    $database->transaction(function () use ($database, $permissions): void {
                        AccessAuthorityLockService::acquire($database);

                        foreach ($permissions as $permission) {
                            $this->writeFile($permission);
                        }
                    });
                }, 'file_permissions.id', 'id');
        });
    }

    /** @param array<int, array<int, array<string, mixed>|null>> $rulesByRole */
    private function writeCollection(\stdClass $permission, array &$rulesByRole): void
    {
        if ($permission->role_name === RoleEnum::SuperAdmin->value) {
            return;
        }

        $rawAction = $permission->action;
        $action = is_string($rawAction) ? CollectionPermissionActionEnum::tryFrom($rawAction) : null;

        if ($permission->role_name === null || $permission->role_organisation_id !== ReleasedAccessDefaults::ORGANISATION_ID || $action === null || $permission->public_id === null
            || $permission->collection_public_id === null || $permission->collection_organisation_id !== ReleasedAccessDefaults::ORGANISATION_ID) {
            throw new RuntimeException("Collection permission {$permission->id} has an invalid source boundary or action.");
        }

        $roleId = (int) $permission->role_id;
        $collectionId = (int) $permission->collection_id;
        $roleRules = $rulesByRole[$roleId] ??= $this->collectionPermissions->bundleForRole($roleId)['rules'];
        $rule = $roleRules[$collectionId] ?? null;
        $conditions = $this->normalization->normalizeItemFilter($rule['item_filter'] ?? null)['rules'] ?? [];
        $constraints = [];

        if ($conditions !== []) {
            $constraints[ExternaResourceRegistryService::ITEM_FILTER] = [
                'version' => 1, 'operator' => 'equals', 'value' => $this->itemFilters->execute($collectionId, $conditions),
            ];
        }

        $scope = new ResourceScopeData('collection', $permission->collection_public_id);
        $source = ExternaResourceRegistryService::COLLECTION_ROLE_SOURCE;
        $this->writeRole((string) $permission->role_public_id, $permission->role_name, ExternaResourceRegistryService::COLLECTIONS, $scope, $action->value, [], $source, $permission->public_id, 0);
        $this->writeRole((string) $permission->role_public_id, $permission->role_name, ExternaResourceRegistryService::ITEMS, $scope, $action->value, $constraints, $source, $permission->public_id, 2);

        if ($action === CollectionPermissionActionEnum::Delete) {
            return;
        }

        $fields = $this->normalization->normalizeFields($rule);

        $fieldFilters = [[]];

        if ($fields !== []) {
            $allowed = [];

            foreach ($fields as $name => $operations) {
                if (! is_string($name) || ! is_array($operations)) {
                    throw new RuntimeException("Collection permission {$permission->id} has an invalid field allowlist entry.");
                }

                if ((bool) ($operations[$action->value] ?? false)) {
                    $allowed[] = trim($name);
                }
            }

            sort($allowed);
            $fieldFilters = array_map(fn (array $names): array => [
                'field-name' => ['version' => 1, 'mode' => 'allowlist', 'values' => $names],
            ], $allowed === [] ? [[]] : array_chunk($allowed, 64));
        }

        foreach ($fieldFilters as $index => $filter) {
            $this->writeRole((string) $permission->role_public_id, $permission->role_name, ExternaResourceRegistryService::FIELDS, $scope, $action->value, [...$constraints, ...$filter], $source, $permission->public_id, 4 + 2 * $index);
        }
    }

    private function writeFile(\stdClass $permission): void
    {
        $rawAction = $permission->action;
        $action = is_string($rawAction) ? FilePermissionActionEnum::tryFrom($rawAction) : null;

        if ($permission->role_name === RoleEnum::SuperAdmin->value || $action === FilePermissionActionEnum::ReadPrivate) {
            return;
        }

        if ($permission->role_name === null || $permission->role_organisation_id !== ReleasedAccessDefaults::ORGANISATION_ID || $permission->public_id === null || $action === null) {
            throw new RuntimeException("File permission {$permission->id} has an invalid source boundary or action.");
        }

        $roleId = (int) $permission->role_id;
        $hasPrivateWitness = DB::table('file_permissions')->where('role_id', $roleId)
            ->where('action', FilePermissionActionEnum::ReadPrivate->value)->where('allowed', true)->exists();
        $constraints = $hasPrivateWitness || $action === FilePermissionActionEnum::Create ? [] : [
            'visibility' => ['version' => 1, 'operator' => 'equals', 'value' => FileAccessEnum::Public->value],
        ];
        $actions = $action === FilePermissionActionEnum::Read ? ['read', 'content', 'transform'] : [$action->value];

        foreach ($actions as $index => $actionKey) {
            $this->writeRole((string) $permission->role_public_id, $permission->role_name, ExternaResourceRegistryService::FILES, new ResourceScopeData('boundary'), $actionKey, $constraints,
                ExternaResourceRegistryService::FILE_ROLE_SOURCE, $permission->public_id, 2 * $index);
        }
    }

    /** @param array<string, mixed> $constraints */
    private function writeRole(string $rolePublicId, string $roleName, string $resource, ResourceScopeData $scope, string $action, array $constraints, string $source, string $sourceId, int $slot): void
    {
        $this->write(GrantSubjectEnum::Role, $rolePublicId, $resource, $scope, $action, $constraints, $source, $sourceId, $slot);

        if ($roleName === RoleEnum::Public->value) {
            $this->write(GrantSubjectEnum::Audience, ExternaResourceRegistryService::PUBLIC_AUDIENCE, $resource, $scope, $action, $constraints, $source, $sourceId, $slot + 1);
        }
    }

    private function writeBaselines(): void
    {
        $publicPrincipals = Principal::query()->forOrganisation(ReleasedAccessDefaults::ORGANISATION_ID)
            ->where('type', 'public-api')->active()->count();

        if ($publicPrincipals > 1) {
            throw new RuntimeException('The organisation has multiple active public API principals.');
        }

        if ($publicPrincipals === 0) {
            $this->principals->createService('public-api', ReleasedAccessDefaults::ORGANISATION_ID, 'Public API');
        }

        $slots = 0;
        $resources = [
            ExternaResourceRegistryService::COLLECTIONS => CollectionPermissionActionEnum::values(),
            ExternaResourceRegistryService::ITEMS => CollectionPermissionActionEnum::values(),
            ExternaResourceRegistryService::FIELDS => CollectionPermissionActionEnum::values(),
            ExternaResourceRegistryService::FILES => ['read', 'content', 'transform', 'create', 'update', 'delete'],
        ];

        foreach ([ExternaResourceRegistryService::SUPER_ADMIN_AUDIENCE, ExternaResourceRegistryService::SERVICE_KEY_AUDIENCE] as $audience) {
            foreach ($resources as $resource => $actions) {
                foreach ($actions as $action) {
                    $this->write(GrantSubjectEnum::Audience, $audience, $resource, new ResourceScopeData('boundary'),
                        $action, [], ExternaResourceRegistryService::BASELINE_SOURCE, ReleasedAccessDefaults::ORGANISATION_ID, $slots++);
                }
            }
        }
    }

    /** @param array<string, mixed> $constraints */
    private function write(GrantSubjectEnum $subjectKind, string $subject, string $resource, ResourceScopeData $scope, string $action, array $constraints,
        string $source, string $sourceId, int $slot): void
    {
        $this->grants->create(new ResourceGrantData(
            $subjectKind, $subject, ReleasedAccessDefaults::ORGANISATION_ID, $resource, $scope, $action, GrantEffectEnum::Allow, $constraints,
            source: $source, sourcePublicId: $sourceId, sourceSlot: $slot, sourceRevision: 1,
        ), isProvisioning: true);
    }
}
