<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Models\ApiKey;
use App\Services\Api\LegacyApiKeyCollectionGrantsService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Data\ResourceScopeData;
use Qiick\Access\Enums\GrantEffectEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\WriteResourceGrantAction;
use Qiick\Access\SuperAdminMutex;
use RuntimeException;

/** Captures a released key's fallback arms in the owner's lane without granting the session those arms. */
final readonly class ImportSpatieFallbackGrantsAction
{
    public function __construct(
        private LegacyApiKeyCollectionGrantsService $legacyGrants,
        private ResourceGrantImportContextService $context,
        private WriteResourceGrantAction $grants,
    ) {}

    /** Run under the upgrade writer fence. A transaction covers the entire key and its audit. */
    public function execute(): int
    {
        $database = DB::connection();
        SuperAdminMutex::assertCommittedIsolation($database);
        $imported = 0;

        foreach (ApiKey::query()->issuedKeys()->whereNotNull('owner_id')->whereNotNull('owner_principal_id')
            ->whereNull('revoked_at')->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
            ->lazyById(250) as $key) {
            $imported += $database->transaction(function () use ($database, $key): int {
                SuperAdminMutex::acquire($database);

                return $this->importKey($database, ApiKey::query()->lockForUpdate()->findOrFail($key->id));
            });
        }

        return $imported;
    }

    private function importKey(Connection $database, ApiKey $key): int
    {
        $source = ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE;
        // A retired arm retains its source slot, so a migration retry cannot resurrect it.
        if ($database->table('resource_grant_source_slots')->where('source', $source)->where('source_public_id', $key->uuid)->exists()) {
            return 0;
        }

        $organisation = $key->organisation_id;
        $owner = $key->owner_principal_id;

        if ($organisation === null || $owner === null) {
            return 0;
        }

        return $this->context->run($organisation, function () use ($database, $key, $owner, $source): int {
            $grantIds = [];

            foreach ($this->derive($database, $key) as $grant) {
                $grantIds[] = $this->grants->create($grant, isProvisioning: true);
            }

            if ($grantIds !== []) {
                activity('access')->event('api_key_spatie_fallback_imported')->performedOn($key)->withProperties([
                    'api_key_public_id' => $key->uuid,
                    'owner_principal_id' => $owner,
                    'grant_public_ids' => $grantIds,
                    'source' => $source,
                ])->log('Existing API key collection access preserved');
            }

            return count($grantIds);
        });
    }

    /** @return \Generator<int, ResourceGrantData> */
    public function derive(Connection $database, ApiKey $key): \Generator
    {
        $source = ExternaResourceRegistryService::SPATIE_FALLBACK_SOURCE;
        $permissions = $this->legacyGrants->forKey($key);
        $organisation = $key->organisation_id;
        $owner = $key->owner_principal_id;

        if ($permissions->isEmpty() || $organisation === null || $owner === null) {
            return;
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

        foreach ($roleArms as $slot => $roleArm) {
            $constraints = json_decode((string) $roleArm->constraints, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($constraints) || $roleArm->scope_kind !== 'collection' || $roleArm->action_kind !== 'single') {
                throw new RuntimeException("Invalid staged role grant for API key {$key->uuid}.");
            }

            yield new ResourceGrantData(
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
            );
        }

    }
}
