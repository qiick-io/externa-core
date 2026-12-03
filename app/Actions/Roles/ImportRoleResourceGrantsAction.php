<?php

declare(strict_types=1);

namespace App\Actions\Roles;

use App\Actions\Collections\WriteCollectionItemFilterAction;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FileAccessEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\RoleEnum;
use App\Models\CollectionPermission;
use App\Models\FilePermission;
use App\Models\Organisation;
use App\Models\Role;
use App\Services\Authorization\ExternaPerimeterActorResolverService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Principals\PrincipalDirectory;
use Qiick\Access\Resources\WriteResourceGrantAction;
use Qiick\Access\SuperAdminMutex;
use RuntimeException;

/** Stages action, item and field grants with one complete role witness per legacy rule. */
final readonly class ImportRoleResourceGrantsAction
{
    public function __construct(
        private WriteResourceGrantAction $grants,
        private WriteCollectionItemFilterAction $itemFilters,
        private ResourceGrantImportContextService $context,
        private PrincipalDirectory $principals,
    ) {}

    /** The caller fences the released role editor for the duration of the restartable import. */
    public function execute(): void
    {
        $database = DB::connection();
        SuperAdminMutex::assertCommittedIsolation($database);

        $this->context->run(Organisation::DEFAULT_ID, function () use ($database): void {
            $database->transaction(function () use ($database): void {
                SuperAdminMutex::acquire($database);
                $this->writeBaselines();
            });

            CollectionPermission::query()->where('allowed', true)->with(['role', 'collection' => fn ($relation) => $relation->withTrashed(), 'collection.fields'])
                ->chunkById(100, function ($permissions) use ($database): void {
                    $database->transaction(function () use ($database, $permissions): void {
                        SuperAdminMutex::acquire($database);

                        foreach ($permissions as $permission) {
                            $this->writeCollection($permission);
                        }
                    });
                });

            FilePermission::query()->where('allowed', true)->with('role')
                ->chunkById(100, function ($permissions) use ($database): void {
                    $database->transaction(function () use ($database, $permissions): void {
                        SuperAdminMutex::acquire($database);

                        foreach ($permissions as $permission) {
                            $this->writeFile($permission);
                        }
                    });
                });
        });
    }

    private function writeCollection(CollectionPermission $permission): void
    {
        $role = $permission->role;
        $collection = $permission->collection;

        if ($role?->name === RoleEnum::SuperAdmin->value) {
            return;
        }

        $rawAction = $permission->getRawOriginal('action');
        $action = is_string($rawAction) ? CollectionPermissionActionEnum::tryFrom($rawAction) : null;

        if ($role === null || $role->organisation_id !== Organisation::DEFAULT_ID || $action === null || $permission->public_id === null
            || $collection?->public_id === null || $collection->organisation_id !== Organisation::DEFAULT_ID) {
            throw new RuntimeException("Collection permission {$permission->getKey()} has an invalid source boundary or action.");
        }

        $rule = $permission->rules;
        $rawFilter = $rule['item_filter'] ?? null;
        $constraints = [];

        if ($rawFilter !== null) {
            $conditions = is_array($rawFilter) ? ($rawFilter['rules'] ?? null) : null;

            if (! is_array($conditions) || ! array_is_list($conditions) || ($rawFilter['logic'] ?? 'and') !== 'and') {
                throw new RuntimeException("Collection permission {$permission->getKey()} has an invalid item filter.");
            }

            if ($conditions !== []) {
                $constraints[ExternaResourceRegistryService::ITEM_FILTER] = [
                    'version' => 1, 'operator' => 'equals', 'value' => $this->itemFilters->execute($collection, $conditions),
                ];
            }
        }

        $scope = new ResourceScopeData('collection', $collection->public_id);
        $source = ExternaResourceRegistryService::COLLECTION_ROLE_SOURCE;
        $this->writeRole($role, ExternaResourceRegistryService::COLLECTIONS, $scope, $action->value, [], $source, $permission->public_id, 0);
        $this->writeRole($role, ExternaResourceRegistryService::ITEMS, $scope, $action->value, $constraints, $source, $permission->public_id, 2);

        if ($action === CollectionPermissionActionEnum::Delete) {
            return;
        }

        $fields = $rule['fields'] ?? [];

        if (! is_array($fields)) {
            throw new RuntimeException("Collection permission {$permission->getKey()} has an invalid field allowlist.");
        }

        $fieldFilters = [[]];

        if ($fields !== []) {
            $allowed = [];

            foreach ($fields as $name => $operations) {
                if (! is_string($name) || ! is_array($operations)) {
                    throw new RuntimeException("Collection permission {$permission->getKey()} has an invalid field allowlist entry.");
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
            $this->writeRole($role, ExternaResourceRegistryService::FIELDS, $scope, $action->value, [...$constraints, ...$filter], $source, $permission->public_id, 4 + 2 * $index);
        }
    }

    private function writeFile(FilePermission $permission): void
    {
        $role = $permission->role;
        $rawAction = $permission->getRawOriginal('action');
        $action = is_string($rawAction) ? FilePermissionActionEnum::tryFrom($rawAction) : null;

        if ($role?->name === RoleEnum::SuperAdmin->value || $action === FilePermissionActionEnum::ReadPrivate) {
            return;
        }

        if ($role === null || $role->organisation_id !== Organisation::DEFAULT_ID || $permission->public_id === null || $action === null) {
            throw new RuntimeException("File permission {$permission->getKey()} has an invalid source boundary or action.");
        }

        $hasPrivateWitness = FilePermission::query()->where('role_id', $role->id)
            ->where('action', FilePermissionActionEnum::ReadPrivate->value)->where('allowed', true)->exists();
        $constraints = $hasPrivateWitness || $action === FilePermissionActionEnum::Create ? [] : [
            'visibility' => ['version' => 1, 'operator' => 'equals', 'value' => FileAccessEnum::Public->value],
        ];
        $actions = $action === FilePermissionActionEnum::Read ? ['read', 'content', 'transform'] : [$action->value];

        foreach ($actions as $index => $actionKey) {
            $this->writeRole($role, ExternaResourceRegistryService::FILES, new ResourceScopeData('boundary'), $actionKey, $constraints,
                ExternaResourceRegistryService::FILE_ROLE_SOURCE, $permission->public_id, 2 * $index);
        }
    }

    /** @param array<string, mixed> $constraints */
    private function writeRole(Role $role, string $resource, ResourceScopeData $scope, string $action, array $constraints, string $source, string $sourceId, int $slot): void
    {
        $this->write(GrantSubjectEnum::Role, $role->id, $resource, $scope, $action, $constraints, $source, $sourceId, $slot);

        if ($role->name === RoleEnum::Public->value) {
            $this->write(GrantSubjectEnum::Audience, ExternaResourceRegistryService::PUBLIC_AUDIENCE, $resource, $scope, $action, $constraints, $source, $sourceId, $slot + 1);
        }
    }

    private function writeBaselines(): void
    {
        $publicPrincipals = Principal::query()->forOrganisation(Organisation::DEFAULT_ID)
            ->where('type', ExternaPerimeterActorResolverService::PUBLIC_PRINCIPAL_TYPE)->active()->count();

        if ($publicPrincipals > 1) {
            throw new RuntimeException('The organisation has multiple active public API principals.');
        }

        if ($publicPrincipals === 0) {
            $this->principals->createService(ExternaPerimeterActorResolverService::PUBLIC_PRINCIPAL_TYPE, Organisation::DEFAULT_ID, 'Public API');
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
                        $action, [], ExternaResourceRegistryService::BASELINE_SOURCE, Organisation::DEFAULT_ID, $slots++);
                }
            }
        }
    }

    /** @param array<string, mixed> $constraints */
    private function write(GrantSubjectEnum $subjectKind, int|string $subject, string $resource, ResourceScopeData $scope, string $action, array $constraints,
        string $source, string $sourceId, int $slot): void
    {
        $this->grants->create(new ResourceGrantData(
            $subjectKind, $subject, Organisation::DEFAULT_ID, $resource, $scope, $action, GrantEffectEnum::Allow, $constraints,
            source: $source, sourcePublicId: $sourceId, sourceSlot: $slot, sourceRevision: 1,
        ), isProvisioning: true);
    }
}
