<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use Laravel\Fortify\Fortify;

/**
 * On mailbox proof, revoke factors on accounts with a pending email change.
 */
final class RevokePreviousEmailFactorsAction
{
    /** The caller holds the user row lock and saves the updated authentication fields. */
    public function execute(User $user, bool $isSignedVerification = false): void
    {
        if (! $user->is_email_change_pending) {
            return;
        }

        $user->passkeys()->delete();
        if ($isSignedVerification && $user->is_two_factor_from_previous_email
            && app(OidcBreakGlassContinuityService::class)->isLastPasswordBreakGlassAccount($user)) {
            // Signed verification can keep the established local fallback. Password recovery clears it.
            $user->forceFill([
                'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt('[]'),
                'is_two_factor_from_previous_email' => false,
                'is_email_change_pending' => false,
            ]);

            return;
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'is_two_factor_from_previous_email' => false,
            'is_email_change_pending' => false,
        ]);
    }
}
