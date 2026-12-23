<?php

namespace App\Actions\Fortify;

use App\Actions\RevokeUnprovenUserCredentialsAction;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Services\Auth\OidcBreakGlassContinuityService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

/**
 * Fortify action that resets a user's password from validated input.
 */
class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    public function __construct(
        private readonly RevokeUnprovenUserCredentialsAction $revokeCredentials,
        private readonly OidcBreakGlassContinuityService $continuity,
    ) {}

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $password = Hash::make($input['password']);

        $user->getConnection()->transaction(function () use ($user, $password): void {
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedUser->email !== $user->getRawOriginal('email')) {
                throw ValidationException::withMessages(['email' => __('The account email changed. Request a new password reset link.')]);
            }

            if (! $lockedUser->hasVerifiedEmail()) {
                // A reset can suspend passwordless sign-in with passkeys of unknown provenance.
                $this->continuity->assertCanRevokePasskeyAccess($lockedUser, hasUsablePasswordAfterChange: true);
            }

            // The new password proves mailbox access. Earlier passkeys may have been
            // enrolled with the password being replaced, so retire them on the first link.
            if (! $lockedUser->is_password_set_by_email_reset) {
                $lockedUser->passkeys()->toBase()->update(['is_pending_sso_link_revocation' => true]);
            }

            if (! $lockedUser->hasVerifiedEmail() || ! $lockedUser->is_password_set_by_email_reset) {
                $this->revokeCredentials->execute($lockedUser, shouldRevokePasskeys: false);
            }

            $lockedUser->forceFill(['password' => $password])->save();
            $lockedUser->forceFill([
                'is_password_set_by_email_reset' => true,
                'is_passkey_sign_in_suspended' => ! $lockedUser->hasVerifiedEmail(),
            ])->save();
            $user->setRawAttributes($lockedUser->getAttributes(), sync: true);
        });
    }
}
