<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Models\ApiKey;
use App\Models\User;
use App\Services\Authorization\ResourceGrantImportContextService;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use RuntimeException;

/** Binds a credential row and its ceiling to a human without rewriting its token or limits. */
final readonly class BindHumanApiKeyAction
{
    public function __construct(
        private PrincipalDirectoryContract $principals,
        private WriteApiKeyCeilingAction $ceilings,
        private ResourceGrantImportContextService $context,
    ) {}

    /** The caller has locked the key, owner and organisation before provisioning. */
    public function execute(ApiKey $key, User $owner, bool $isLegacyImport = false): void
    {
        $organisation = $key->organisation_id;
        $hasLegacyUnverifiedOwner = $isLegacyImport && $owner->email_verified_at === null;

        if ($organisation === null || $key->owner_id !== $owner->id || ! $owner->is_active || $owner->trashed()
            || ($owner->email_verified_at === null && ! $hasLegacyUnverifiedOwner)) {
            throw new RuntimeException("API key {$key->uuid} has an ineligible human owner.");
        }

        if ($key->owner_principal_id !== null) {
            return;
        }

        $this->context->run($organisation, function () use ($key, $owner, $organisation, $hasLegacyUnverifiedOwner): void {
            $principal = $this->principals->forMember($owner, $organisation, isProvisioning: true);

            if (! $this->principals->isActive($principal->id)) {
                throw new RuntimeException("API key {$key->uuid} has an inactive human principal.");
            }

            // A human credential uses the user principal as its own root. Access requires an ownerless ceiling for that shape.
            $profile = $this->principals->createService('ceiling', $organisation, 'API key ceiling', metadata: [
                'api_key_public_id' => $key->uuid,
            ]);
            $this->ceilings->execute($key, $profile);
            $binding = [
                'owner_principal_id' => $principal->id,
                'ceiling_principal_id' => $profile->id,
                'ceiling_version' => (int) $key->getRawOriginal('ceiling_version', 1),
                'has_legacy_unverified_owner' => $hasLegacyUnverifiedOwner,
            ];
            ApiKey::query()->whereKey($key->id)->toBase()->update($binding);
            $key->forceFill($binding)->syncOriginalAttributes(array_keys($binding));

            if ($hasLegacyUnverifiedOwner) {
                activity('access')->event('api_key_unverified_owner_imported')->withProperties([
                    'api_key_public_id' => $key->uuid,
                    'owner_principal_id' => $principal->id,
                    'ceiling_principal_id' => $profile->id,
                ])->log('Existing API key bound to its unverified owner');
            }
        });
    }
}
