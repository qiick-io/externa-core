<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FilePermissionActionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\ApiKeyUpgradeReportService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\ExternaResourceRegistryService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Database\Eloquent\Builder;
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

/** Imports active released keys with an auditable owner and separate enumerated ceiling for each key. */
final readonly class ImportOwnerlessApiKeysAction
{
    public function __construct(
        private ApiKeyUpgradeReportService $report,
        private EffectivePermissionResolverService $permissions,
        private PrincipalDirectory $principals,
        private ResourceGrantImportContextService $context,
        private WriteResourceGrantAction $grants,
    ) {}

    /** The v1.5.5 store has a single boundary. The organiser lock makes retries and concurrent runs safe. */
    public function execute(): int
    {
        $connection = DB::connection();
        SuperAdminMutex::assertCommittedIsolation($connection);

        return $connection->transaction(function () use ($connection): int {
            SuperAdminMutex::acquire($connection);
            $keys = ApiKey::query()->issuedKeys()->where('organisation_id', Organisation::DEFAULT_ID)
                ->whereNull('owner_id')->whereNull('owner_principal_id')->whereNull('revoked_at')
                ->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
                ->orderBy('id')->lockForUpdate()->with('role')->get();

            if ($keys->isEmpty()) {
                return 0;
            }

            $this->permissions->forget();
            $plan = $this->report->serviceRootForKeys(array_values($keys->all()));

            if ($plan?->rootUserId === null) {
                throw new RuntimeException('Default organisation: active ownerless API keys require an active verified administrator.');
            }

            $root = User::query()->where('is_active', true)->whereNotNull('email_verified_at')->lockForUpdate()->findOrFail($plan->rootUserId);
            $rootPrincipal = $this->principals->forMember($root, Organisation::DEFAULT_ID, isProvisioning: true);
            $owner = $this->servicePrincipal($rootPrincipal);

            return $this->context->run(Organisation::DEFAULT_ID, function () use ($keys, $owner, $rootPrincipal): int {
                foreach ($keys as $key) {
                    $ceiling = $this->principals->createService('ceiling', Organisation::DEFAULT_ID, 'Imported API key ceiling', $rootPrincipal, metadata: [
                        'api_key_public_id' => $key->uuid,
                    ]);
                    $this->writeCeiling($key, $ceiling);
                    ApiKey::query()->whereKey($key->id)->toBase()->update([
                        'owner_principal_id' => $owner->id,
                        'ceiling_principal_id' => $ceiling->id,
                    ]);

                    activity('access')->event('api_key_service_owner_imported')->withProperties([
                        'api_key_public_id' => $key->uuid,
                        'service_principal_id' => $owner->id,
                        'ceiling_principal_id' => $ceiling->id,
                    ])->log('Existing API key bound to a service principal');
                }

                return $keys->count();
            });
        });
    }

    private function servicePrincipal(Principal $root): Principal
    {
        $existingPrincipals = Principal::query()->forOrganisation(Organisation::DEFAULT_ID)->where('type', 'service')->active()->get()
            ->where('metadata.provenance', ReplaceApiKeyServicePrincipalAction::PROVENANCE);

        if ($existingPrincipals->count() > 1) {
            throw new RuntimeException('The organisation already has more than one imported API key service principal.');
        }

        $existing = $existingPrincipals->first();

        if ($existing instanceof Principal) {
            if ($existing->owner_principal_id !== $root->id) {
                throw new RuntimeException('The existing service principal has a different responsible administrator. Review the preflight before continuing.');
            }

            return $existing;
        }

        return $this->principals->createService('service', Organisation::DEFAULT_ID, 'Imported API keys', $root, metadata: [
            'provenance' => ReplaceApiKeyServicePrincipalAction::PROVENANCE,
        ]);
    }

    private function writeCeiling(ApiKey $key, Principal $ceiling): void
    {
        $role = $key->role;

        if (! $role instanceof Role || $role->name === RoleEnum::SuperAdmin->value) {
            return;
        }

        if ($role->public_id === null || $role->organisation_id !== Organisation::DEFAULT_ID) {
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
            GrantSubjectEnum::Principal, $ceiling->id, Organisation::DEFAULT_ID, $resourceType, new ResourceScopeData('boundary'), $action, GrantEffectEnum::Allow, $constraints,
            source: ExternaResourceRegistryService::CREDENTIAL_SOURCE, sourcePublicId: $key->uuid, sourceSlot: $slot, sourceRevision: 1,
        ), isProvisioning: true);
    }
}
