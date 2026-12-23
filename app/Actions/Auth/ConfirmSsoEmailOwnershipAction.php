<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Actions\RevokeUnprovenUserCredentialsAction;
use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use App\Services\Auth\OidcEmailOwnershipService;
use RuntimeException;

/**
 * Applies password recovery or signed verification under the current address lock.
 */
final readonly class ConfirmSsoEmailOwnershipAction
{
    public function __construct(
        private RevokePreviousEmailFactorsAction $previousFactors,
        private RevokeUnprovenUserCredentialsAction $unprovenCredentials,
        private OidcBreakGlassContinuityService $continuity,
        private OidcEmailOwnershipService $emailOwnership,
    ) {}

    public function execute(User $user, ?string $passwordHash = null, bool $isOperatorVerification = false): bool
    {
        return $user->getConnection()->transaction(function () use ($user, $passwordHash, $isOperatorVerification): bool {
            $current = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();

            if ($current === null || ! $current->is_active || $current->email !== $user->getRawOriginal('email')) {
                return false;
            }

            $isPasswordReset = $passwordHash !== null;
            $hasPendingEmailChange = $current->is_email_change_pending;
            $hasVerifiedEmail = $current->hasVerifiedEmail();

            if (! $isPasswordReset && $hasVerifiedEmail && ! $hasPendingEmailChange) {
                return true;
            }

            if ($isPasswordReset) {
                if (! $hasVerifiedEmail) {
                    $this->continuity->assertCanRevokePasskeyAccess($current, hasUsablePasswordAfterChange: true);
                }

                // A first reset retires earlier passkeys on automatic linking. Pending
                // changes discard those passkeys immediately instead.
                if (! $hasPendingEmailChange && ! $current->is_password_set_by_email_reset) {
                    $current->passkeys()->toBase()->update(['is_pending_sso_link_revocation' => true]);
                }

                if (! $hasVerifiedEmail || ! $current->is_password_set_by_email_reset) {
                    $this->unprovenCredentials->execute($current, shouldRevokePasskeys: false);
                }

                $current->password = $passwordHash;
            } else {
                $current->clearUnconfirmedTwoFactor();

                if ($hasPendingEmailChange && ! $isOperatorVerification) {
                    $this->continuity->assertCanRevokePasskeyAccess(
                        $current,
                        hasUsablePasswordAfterChange: $current->password !== null && $current->is_two_factor_from_previous_email,
                    );
                }

                $this->unprovenCredentials->execute(
                    $current,
                    shouldRevokeApiCredentials: false,
                    shouldRevokePasskeys: ! $hasPendingEmailChange || $isOperatorVerification,
                    shouldRevokeTotp: $isOperatorVerification,
                );
            }

            $this->previousFactors->execute($current, isSignedVerification: ! $isPasswordReset && ! $isOperatorVerification);

            // A reset of a pending address proves the change. Ordinary resets continue to
            // require separate mailbox verification before the first automatic SSO link.
            if (! $isPasswordReset || $hasPendingEmailChange) {
                $verifiedAt = $current->freshTimestamp();
                $current->forceFill([
                    'email_verified_at' => $current->email_verified_at ?? $verifiedAt,
                    'email_ownership_verified_at' => $verifiedAt,
                ]);
            }

            $current->forceFill(['is_passkey_sign_in_suspended' => ! $current->hasVerifiedEmail()]);

            if (! $current->save()) {
                throw new RuntimeException('Unable to record mailbox ownership.');
            }

            if ($isPasswordReset) {
                // A password write clears prior provenance. Only a completed reset sets it.
                $current->forceFill(['is_password_set_by_email_reset' => true])->save();
            }

            $this->emailOwnership->revokeStaleLinks($current);
            $user->setRawAttributes($current->getAttributes(), sync: true);

            return true;
        });
    }
}
