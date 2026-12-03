<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Api\ApiKeyUpgradeReportService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\ResourceGrantImportContextService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Principals\PrincipalDirectory;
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
        private WriteApiKeyCeilingAction $writeCeiling,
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
                    $this->writeCeiling->execute($key, $ceiling);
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
}
