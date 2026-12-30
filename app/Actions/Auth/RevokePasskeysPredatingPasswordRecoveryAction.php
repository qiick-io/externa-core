<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Actions\RevokeUnprovenUserCredentialsAction;
use App\Models\User;

/** Withdraws passkeys marked during password recovery when an automatic SSO link is created. */
final readonly class RevokePasskeysPredatingPasswordRecoveryAction
{
    public function __construct(
        private DeletePasskeyAction $deletePasskey,
        private RevokeUnprovenUserCredentialsAction $revokeCredentials,
    ) {}

    /** The caller locks the user row within the automatic-link transaction. */
    public function execute(User $user): void
    {
        $passkeys = $user->passkeys()->where('is_pending_sso_link_revocation', true)->get();

        if ($passkeys->isEmpty()) {
            return;
        }

        foreach ($passkeys as $passkey) {
            $this->deletePasskey->execute($user, $passkey);
        }

        $this->revokeCredentials->execute($user, shouldRevokeApiCredentials: false, shouldRevokePasskeys: false);
    }
}
