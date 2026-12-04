<?php

declare(strict_types=1);

namespace App\Actions\ApiKeys;

use App\Models\ApiKey;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Principals\Principal;
use Qiick\Access\Principals\PrincipalDirectory;
use Qiick\Access\Resources\CredentialCeilingService;

/** Moves a credential's enumerated profile to a ceiling bound to the replacement human root. */
final readonly class ReplaceApiKeyCeilingAction
{
    public function __construct(
        private PrincipalDirectory $principals,
        private CredentialCeilingService $ceilings,
    ) {}

    /** The caller holds the service, keys and Access writer lock for the transaction. */
    public function execute(ApiKey $key, Principal $previousCeiling, Principal $newRoot): Principal
    {
        $organisationId = $previousCeiling->organisation_id;

        abort_unless(DB::transactionLevel() > 0 && $organisationId !== null && $organisationId === $newRoot->organisation_id, 409,
            'The key ceiling cannot be replaced outside its organisation transaction.');

        $ceiling = $this->principals->createService('ceiling', $organisationId, $previousCeiling->name, $newRoot, metadata: [
            'api_key_public_id' => $key->uuid,
            'replaces_ceiling_id' => $previousCeiling->id,
        ]);

        if ($previousCeiling->expires_at !== null) {
            $ceiling->forceFill(['expires_at' => $previousCeiling->expires_at])->save();
        }

        $this->ceilings->rebind($previousCeiling->id, $ceiling->id, $organisationId, 'service-root-replaced', isProvisioning: true);

        return $ceiling;
    }
}
