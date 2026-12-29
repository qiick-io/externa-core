<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\CollectionStatusEnum;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Database\Migrations\Support\ReleasedAccessDefaults;
use Database\Migrations\Support\ReleasedCredentialSnapshot;
use Database\Migrations\Support\ReleasedFallbackPermissionService;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\WriteResourceGrantAction;
use RuntimeException;

/** Captures a released key's fallback arms in the owner's lane without granting the session those arms. */
final readonly class ImportSpatieFallbackGrantsAction
{
    public function __construct(
        private ReleasedFallbackPermissionService $legacyPermissions,
        private TeamContextContract $teams,
        private ResourceGrantImportContextService $context,
        private WriteResourceGrantAction $grants,
    ) {}

    /** Run under the upgrade writer fence. A transaction covers the entire key and its audit. */
    public function execute(): int
    {
        $database = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($database);
        $imported = 0;

        foreach (ReleasedCredentialSnapshot::query()->whereNull('oauth_client_id')->whereNotNull('owner_id')->whereNotNull('owner_principal_id')
            ->whereNull('revoked_at')->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->lazyById(250) as $key) {
            $imported += $database->transaction(function () use ($database, $key): int {
                AccessAuthorityLockService::acquire($database);

                return $this->importKey($database, ReleasedCredentialSnapshot::query()->lockForUpdate()->findOrFail($key->id));
            });
        }

        return $imported;
    }

    private function importKey(Connection $database, ReleasedCredentialSnapshot $key): int
    {
        $source = ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE;
        // A retired arm retains its source slot, so a migration retry cannot resurrect it.
        if ($database->table('resource_grant_source_slots')->where('source', $source)->where('source_public_id', $key->uuid)->exists()) {
            return 0;
        }

        $permissions = $this->permissionsForKey($key);
        $organisation = $key->organisation_id;
        $owner = $key->owner_principal_id;

        if ($permissions->isEmpty() || $organisation === null || $owner === null) {
            return 0;
        }

        $roleArms = $database->table('resource_grants')->where('source', ExternaResourceRegistryService::COLLECTION_ROLE_SOURCE)
            ->whereIn('source_public_id', $permissions->pluck('public_id')->all())
            ->where('organisation_id', $organisation)->where('role_id', $key->role_id)
            ->where('subject_kind', GrantSubjectEnum::Role->value)->where('effect', GrantEffectEnum::Allow->value)
            ->whereNull('revoked_at')->orderBy('id')->get();

        $armsByPermission = $roleArms->groupBy('source_public_id');

        foreach ($permissions as $permission) {
            $resourceTypes = $armsByPermission->get($permission->public_id)?->pluck('resource_type')->all() ?? [];

            if (! in_array(ExternaResourceRegistryService::COLLECTIONS, $resourceTypes, true)
                || ! in_array(ExternaResourceRegistryService::ITEMS, $resourceTypes, true)) {
                throw new RuntimeException("Missing staged role grant for API key {$key->uuid} and permission {$permission->public_id}.");
            }
        }

        return $this->context->run($organisation, function () use ($roleArms, $key, $owner, $organisation, $source): int {
            $grantIds = [];

            foreach ($roleArms as $slot => $roleArm) {
                $constraints = json_decode((string) $roleArm->constraints, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($constraints) || $roleArm->scope_kind !== 'collection' || $roleArm->action_kind !== 'single') {
                    throw new RuntimeException("Invalid staged role grant for API key {$key->uuid}.");
                }

                $grantIds[] = $this->grants->create(new ResourceGrantData(
                    GrantSubjectEnum::Principal,
                    $owner,
                    $organisation,
                    (string) $roleArm->resource_type,
                    new ResourceScopeData('collection', $roleArm->scope_public_id),
                    (string) $roleArm->action_key,
                    GrantEffectEnum::Allow,
                    [...$constraints, ExternaResourceRegistryService::COMPATIBILITY_KEY => ['version' => 1, 'operator' => 'equals', 'value' => $key->uuid]],
                    source: $source,
                    sourcePublicId: $key->uuid,
                    sourceSlot: $slot,
                    sourceRevision: 1,
                ), isProvisioning: true);
            }

            if ($grantIds !== []) {
                activity('access')->event('api_key_spatie_fallback_imported')->performedOn($key)->withProperties([
                    'key_public_id' => $key->uuid,
                    'owner_principal_id' => $owner,
                    'grant_public_ids' => $grantIds,
                    'source' => $source,
                ])->log('Existing API key collection access preserved');
            }

            return count($grantIds);
        });
    }

    /**
     * Match only the collection grants the released reader supplied through
     * an active Spatie-only owner. Any explicit owner ACL takes precedence.
     *
     * @return Collection<int, \stdClass>
     */
    private function permissionsForKey(ReleasedCredentialSnapshot $key): Collection
    {
        if (! $key->isActive() || $key->oauth_client_id !== null) {
            return collect();
        }

        $owner = DB::table('users')->whereNull('deleted_at')->where('is_active', true)->where('id', $key->owner_id)->first();
        $role = DB::table('roles')->where('id', $key->role_id)->first();

        if ($owner === null || $role === null || $role->name === 'super-admin') {
            return collect();
        }

        $authority = $this->legacyPermissions->forMember($key->owner_id, $this->teams->currentId());
        $organisation = $key->organisation_id ?? ReleasedAccessDefaults::ORGANISATION_ID;

        if ($authority['isSuperAdmin'] || ! in_array('can-show-collections', $authority['permissionNames'], true)
            || $organisation !== (DB::table('organisation_user')->where('user_id', $owner->id)->value('organisation_id') ?? ReleasedAccessDefaults::ORGANISATION_ID)
            || $organisation !== ($role->organisation_id ?? ReleasedAccessDefaults::ORGANISATION_ID)
            || DB::table('collection_permissions')->whereIn('role_id', $authority['roleIds'])->where('allowed', true)->exists()) {
            return collect();
        }

        $canEdit = in_array('can-edit-collections', $authority['permissionNames'], true);
        $collectionActions = $key->collectionActions();

        return DB::table('collection_permissions')->where('collection_permissions.role_id', $key->role_id)
            ->where('collection_permissions.allowed', true)
            ->leftJoin('collections', function ($join): void {
                $join->on('collections.id', '=', 'collection_permissions.collection_id')->whereNull('collections.deleted_at');
            })
            ->select('collection_permissions.public_id', 'collection_permissions.action',
                'collections.slug', 'collections.status', 'collections.organisation_id')
            ->orderBy('collection_permissions.id')->get()
            ->filter(function (object $permission) use ($key, $organisation, $canEdit, $collectionActions): bool {
                $action = $permission->action === null ? null : CollectionPermissionActionEnum::from($permission->action);

                return $action !== null
                    && $permission->status !== null && CollectionStatusEnum::from($permission->status) === CollectionStatusEnum::Active
                    && ($permission->organisation_id ?? ReleasedAccessDefaults::ORGANISATION_ID) === $organisation
                    && ($action === CollectionPermissionActionEnum::Read || $canEdit)
                    && in_array($action->value, $collectionActions, true)
                    && $key->allowsCollectionSlug($permission->slug);
            })->values();
    }
}
