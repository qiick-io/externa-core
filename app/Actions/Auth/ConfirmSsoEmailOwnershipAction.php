<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Actions\RevokeUnprovenUserCredentialsAction;
use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use App\Services\Auth\OidcEmailOwnershipService;
use Illuminate\Support\Facades\Password;
use RuntimeException;

/**
 * Applies password recovery or signed verification under the current address lock.
 */
final readonly class ConfirmSsoEmailOwnershipAction
{
    public function __construct(
        private RevokePreviousEmailFactorsAction $previousFactors,
        private RevokeUnprovenUserCredentialsAction $unprovenCredentials,
        private RevokeRecoveredAccountAccessAction $recoveredAccess,
        private OidcBreakGlassContinuityService $continuity,
        private OidcEmailOwnershipService $emailOwnership,
    ) {}

    public function execute(User $user, ?string $passwordHash = null, bool $isOperatorVerification = false, ?string $resetToken = null): bool
    {
        return $user->getConnection()->transaction(function () use ($user, $passwordHash, $isOperatorVerification, $resetToken): bool {
            $current = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();

            if ($current === null || ! $current->is_active || $current->email !== $user->getRawOriginal('email')
                || $current->email_change_version !== $user->getRawOriginal('email_change_version')) {
                return false;
            }

            $isPasswordReset = $passwordHash !== null;
            $hasPendingEmailChange = $current->is_email_change_pending;
            $hasVerifiedEmail = $current->hasVerifiedEmail();

            if (! $isPasswordReset && $hasVerifiedEmail && ! $hasPendingEmailChange) {
                return true;
            }

            if ($isPasswordReset) {
                $broker = Password::broker(config('fortify.passwords'));
                if (! $hasVerifiedEmail || $resetToken === null || ! $broker->tokenExists($current, $resetToken)) {
                    return false;
                }
                $broker->deleteToken($current);

                // A first reset retires earlier passkeys on automatic linking. Pending
                // changes discard those passkeys immediately instead.
                if (! $hasPendingEmailChange && ! $current->is_password_set_by_email_reset) {
                    $current->passkeys()->toBase()->update(['is_pending_sso_link_revocation' => true]);
                }

                $this->recoveredAccess->execute($current, 'reset their password by email', $current, hasProvenMailbox: true);

                $current->password = $passwordHash;
            } elseif ($isOperatorVerification) {
                $this->recoveredAccess->execute($current, 'had their mailbox verified by an operator', shouldRevokeFactors: true, hasProvenMailbox: true);
                activity('auth')->performedOn($current)->event('email_ownership_verified_by_operator')->log('Email ownership verified by operator');
            } else {
                $current->clearUnconfirmedTwoFactor();

                if ($hasPendingEmailChange) {
                    $this->continuity->assertCanRevokePasskeyAccess(
                        $current,
                        hasUsablePasswordAfterChange: $current->password !== null && $current->is_two_factor_from_previous_email,
                    );
                }

                $this->unprovenCredentials->execute(
                    $current,
                    shouldRevokeApiCredentials: false,
                    shouldRevokePasskeys: ! $hasPendingEmailChange,
                );
            }

            $this->previousFactors->execute($current, isSignedVerification: ! $isPasswordReset && ! $isOperatorVerification);

            if (! $isPasswordReset) {
                Password::broker(config('fortify.passwords'))->deleteToken($current);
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
