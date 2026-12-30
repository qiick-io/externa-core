<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Api\ApiKeyUpgradeReportService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\OrganisationScopeService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Principals\Principal;
use RuntimeException;

/** Imports active released keys with an auditable owner and separate enumerated ceiling for each key. */
final readonly class ImportOwnerlessApiKeysAction
{
    public function __construct(
        private ApiKeyUpgradeReportService $report,
        private EffectivePermissionResolverService $permissions,
        private OrganisationScopeService $organisations,
        private PrincipalDirectoryContract $principals,
        private ResourceGrantImportContextService $context,
        private WriteApiKeyCeilingAction $writeCeiling,
    ) {}

    /** Each key commits separately. A resumed organisation keeps the root selected on its first commit. */
    public function execute(): int
    {
        $database = DB::connection();
        AccessAuthorityLockService::assertCommittedIsolation($database);
        $organisationIds = $this->pendingKeys()->whereNotNull('organisation_id')->distinct()->orderBy('organisation_id')->pluck('organisation_id');
        $imported = 0;

        foreach ($organisationIds as $organisation) {
            $imported += $this->organisations->runInOrganisation($organisation, fn (): int => $this->importOrganisation($organisation));
        }

        return $imported;
    }

    private function importOrganisation(string $organisation): int
    {
        $keys = $this->pendingKeys()->where('organisation_id', $organisation)->with('role');
        $this->permissions->forget();
        $service = $this->report->importedServicePrincipal($organisation);
        $proposedRootId = $service === null
            ? $this->report->serviceRootForKeys($keys->lazyById(100), $organisation, shouldReportLosses: false)->rootUserId
            : null;

        $database = DB::connection();
        $imported = 0;

        foreach ($keys->lazyById(100) as $record) {
            $imported += $database->transaction(function () use ($database, $record, $organisation, $proposedRootId): int {
                AccessAuthorityLockService::acquire($database);
                $key = $this->pendingKeys()->where('organisation_id', $organisation)->lockForUpdate()->find($record->id);

                if ($key === null) {
                    return 0;
                }

                $service = $this->report->importedServicePrincipal($organisation);
                $root = $this->responsibleUser($organisation, $service, $proposedRootId);
                $rootPrincipal = $this->principals->forMember($root, $organisation, isProvisioning: true);
                $owner = $service ?? $this->principals->createService('service', $organisation, 'Imported API keys', $rootPrincipal, metadata: [
                    'provenance' => ReplaceApiKeyServicePrincipalAction::PROVENANCE,
                ]);

                $this->context->run($organisation, function () use ($key, $organisation, $owner, $rootPrincipal): void {
                    $ceiling = $this->principals->createService('ceiling', $organisation, 'Imported API key ceiling', $rootPrincipal, metadata: [
                        'api_key_public_id' => $key->uuid,
                    ]);
                    $this->writeCeiling->execute($key, $ceiling);
                    ApiKey::query()->whereKey($key->id)->toBase()->update([
                        'owner_principal_id' => $owner->id,
                        'ceiling_principal_id' => $ceiling->id,
                    ]);

                    activity('access')->event('api_key_service_owner_imported')->withProperties([
                        'key_public_id' => $key->uuid,
                        'service_principal_id' => $owner->id,
                        'ceiling_principal_id' => $ceiling->id,
                        'organisation_id' => $organisation,
                    ])->log('Existing API key bound to a service principal');
                });

                return 1;
            });
        }

        return $imported;
    }

    private function responsibleUser(string $organisation, ?Principal $service, ?int $proposedRootId): User
    {
        $rootPrincipal = $service === null ? null : Principal::query()->forOrganisation($organisation)
            ->where('type', 'user')->active()->lockForUpdate()->find($service->owner_principal_id);
        $userId = $service === null ? $proposedRootId : $rootPrincipal?->user_id;
        $root = $userId === null ? null : $this->report->usersInOrganisation($organisation)->lockForUpdate()->find($userId);

        $this->permissions->forget();
        if ($root === null || ! $this->report->isEligibleServiceRoot($root)) {
            throw new RuntimeException("Organisation {$organisation}: active ownerless API keys require an active verified administrator.");
        }

        return $root;
    }

    /** @return Builder<ApiKey> */
    private function pendingKeys(): Builder
    {
        return ApiKey::query()->issuedKeys()->whereNull('owner_id')->whereNull('owner_principal_id')->whereNull('revoked_at')
            ->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>=', now()));
    }
}
