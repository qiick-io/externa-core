<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use App\Services\Api\ApiKeyOwnerLifecycleService;
use App\Services\Auth\OidcBreakGlassContinuityService;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;

/**
 * Deletes a passkey after the SSO-only break-glass continuity check (#828).
 *
 * Bound into the container as {@see DeletePasskey} through a thin invokable adapter so the
 * package keeps calling `__invoke` while this action stays on the repo's `execute()` contract.
 */
final class DeletePasskeyAction
{
    public function __construct(
        private readonly OidcBreakGlassContinuityService $breakGlassContinuity,
        private readonly ApiKeyOwnerLifecycleService $credentials,
    ) {}

    /**
     * Remove the passkey and OAuth grants together after the break-glass check.
     */
    public function execute(Authenticatable $user, Passkey $passkey): void
    {
        if (! $user instanceof User) {
            (new DeletePasskey)($user, $passkey);

            return;
        }

        $user->getConnection()->transaction(function () use ($user, $passkey): void {
            // Consent takes the same owner lock before issuing a grant.
            $owner = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $currentPasskey = $owner->passkeys()->whereKey($passkey->getKey())->firstOrFail();
            $this->breakGlassContinuity->assertCanDestroyPasskey($owner, $currentPasskey);

            (new DeletePasskey)($owner, $currentPasskey);

            if (! $currentPasskey->exists) {
                $this->credentials->revokeForOwner($owner, 'removed a passkey', $owner, shouldDeactivatePrincipal: false, shouldOnlyRevokeOAuthGrants: true);
            }
        });
    }
}
