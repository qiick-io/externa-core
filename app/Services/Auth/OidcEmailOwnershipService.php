<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Qiick\Oidc\Data\AuthenticatedIdentityData;
use Qiick\Oidc\Enums\LoginRefusalReasonEnum;
use Qiick\Oidc\Exceptions\LoginRefusedException;
use Qiick\Oidc\Models\UserIdentity;

/**
 * Checks the local mailbox association before the package resolves an SSO login.
 */
final class OidcEmailOwnershipService
{
    /**
     * Call inside the login transaction so an email update cannot race a relink.
     */
    public function assertCanAuthenticate(AuthenticatedIdentityData $identity): void
    {
        $identities = UserIdentity::query()
            ->where('issuer', $identity->issuer)
            ->where('subject', $identity->subject);
        $linkedUserId = $identities->value('user_id');

        if ($linkedUserId !== null) {
            $user = User::query()->lockForUpdate()->find($linkedUserId);
            $linked = $identities->lockForUpdate()->first();

            if (! $user instanceof User || $linked === null || $linked->user_id !== $user->id
                || ! $this->hasMatchingLink($user, $linked, $identity->claims)) {
                throw new LoginRefusedException(LoginRefusalReasonEnum::AccountNotLinked);
            }

            return;
        }

        $email = $identity->claim('email');
        if (is_string($email)) {
            $email = User::normaliseEmail($email);
            $localUser = User::query()->where('email', $email)->lockForUpdate()->first();
            // The maintenance release also recorded administrator-established addresses.
            if ($localUser !== null && User::normaliseEmail($localUser->email) === $email
                && ! $localUser->hasVerifiedEmail() && ! $localUser->is_sso_auto_link_allowed) {
                throw new LoginRefusedException(LoginRefusalReasonEnum::LocalEmailNotVerified);
            }
        }
    }

    /**
     * Imported subjects lack a trusted email snapshot. Require a verified
     * claim for those links until the user can link through the regular flow.
     *
     * @param  array<array-key, mixed>  $claims
     */
    public function hasMatchingLink(User $user, UserIdentity $linked, array $claims): bool
    {
        if (is_string($linked->email_at_link) && $linked->link_method !== 'legacy_import') {
            return User::normaliseEmail($linked->email_at_link) === User::normaliseEmail($user->email);
        }

        return $this->hasMatchingVerifiedClaim($user, $claims);
    }

    /** @param array<array-key, mixed> $claims */
    public function hasMatchingVerifiedClaim(User $user, array $claims): bool
    {
        $email = $claims['email'] ?? null;

        return is_string($email)
            && in_array($claims['email_verified'] ?? null, [true, 'true'], true)
            && User::normaliseEmail($email) === User::normaliseEmail($user->email);
    }
}
