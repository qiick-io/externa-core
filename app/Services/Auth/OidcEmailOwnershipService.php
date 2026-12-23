<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Qiick\Oidc\Data\AuthenticatedIdentityData;
use Qiick\Oidc\Enums\LoginRefusalReasonEnum;
use Qiick\Oidc\Exceptions\LoginRefusedException;
use Qiick\Oidc\Models\UserIdentity;
use Spatie\Activitylog\Models\Activity;

/**
 * Coordinates account email ownership with the package's OIDC login and linking.
 */
final class OidcEmailOwnershipService
{
    /**
     * Serialize linking with account changes. Retry in a fresh transaction if
     * a concurrent request linked this same subject after our snapshot.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $authenticate
     * @return TResult
     */
    public function authenticate(AuthenticatedIdentityData $identity, Closure $authenticate): mixed
    {
        $login = function () use ($identity, $authenticate): mixed {
            $this->assertCanAuthenticate($identity);

            return $authenticate();
        };

        try {
            return DB::transaction($login, 3);
        } catch (UniqueConstraintViolationException|LoginRefusedException $exception) {
            if (($exception instanceof LoginRefusedException && ! in_array($exception->reason, [LoginRefusalReasonEnum::LinkedToAnotherIdentity, LoginRefusalReasonEnum::NoLinkedUser], true))
                || ! $this->identityQuery($identity)->useWritePdo()->exists()) {
                throw $exception;
            }

            return DB::transaction($login, 3);
        }
    }

    /**
     * Delete mismatched assertions. Links whose provider sent no email have
     * the previous local address as their binding when an address changes.
     * The caller holds the user's row lock.
     */
    public function revokeStaleLinks(User $user, ?string $previousEmail = null): void
    {
        $currentEmail = User::normaliseEmail($user->email);
        $previousEmail = $previousEmail === null ? null : User::normaliseEmail($previousEmail);
        $links = $user->ssoIdentities()->lockForUpdate()->get();
        $lastEmailChange = $previousEmail === null && $links->contains(fn (UserIdentity $link): bool => $this->assertedEmail($link) === null)
            ? $this->latestHistoricalEmailChange($user, $currentEmail)
            : null;
        $removedSubjects = [];

        foreach ($links as $linked) {
            $binding = $this->assertedEmail($linked) ?? $previousEmail;
            $isStale = $binding === null
                ? $lastEmailChange !== null && $linked->created_at?->lt($lastEmailChange) === true
                : $binding !== $currentEmail;
            if ($isStale) {
                $removedSubjects[] = $linked->subject;
                $linked->delete();
            }
        }

        if (in_array($user->oidc_sub, $removedSubjects, true)) {
            $user->forceFill(['oidc_sub' => null])->save();
        }
    }

    private function assertCanAuthenticate(AuthenticatedIdentityData $identity): void
    {
        $identities = $this->identityQuery($identity);
        $linkedUserId = $identities->value('user_id');

        if ($linkedUserId !== null) {
            $user = User::query()->lockForUpdate()->find($linkedUserId);
            $linked = $identities->lockForUpdate()->first();

            if (! $user instanceof User || $linked === null || $linked->user_id !== $user->id
                || ! $this->hasMatchingLink($user, $linked, $identity->claims)) {
                throw new LoginRefusedException(LoginRefusalReasonEnum::AccountNotLinked);
            }

            if ($this->assertedEmail($linked) === null && $this->hasMatchingVerifiedClaim($user, $identity->claims)) {
                // Capture an assertion from the validated ID token or UserInfo
                // for future step-up callbacks that release only the subject.
                $linked->forceFill([
                    'email_at_link' => User::normaliseEmail($user->email),
                    'email_verified_at_link' => true,
                ])->save();
            }

            return;
        }

        $email = $identity->claim('email');
        if (is_string($email)) {
            $email = User::normaliseEmail($email);
            $localUser = User::query()->where('email', $email)->lockForUpdate()->first();
            if ($localUser !== null && User::normaliseEmail($localUser->email) === $email
                && ! $localUser->hasVerifiedEmail() && ! $localUser->is_sso_auto_link_allowed) {
                throw new LoginRefusedException(LoginRefusalReasonEnum::LocalEmailNotVerified);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $claims
     */
    public function hasMatchingLink(User $user, UserIdentity $linked, array $claims): bool
    {
        $assertedEmail = $this->assertedEmail($linked);
        if ($assertedEmail !== null) {
            return $assertedEmail === User::normaliseEmail($user->email);
        }

        // A legacy subject may have survived an address change before this
        // release. Establish a provider assertion before trusting that link.
        if ($linked->link_method === 'legacy_import' || $user->oidc_sub === $linked->subject) {
            return $this->hasMatchingVerifiedClaim($user, $claims);
        }

        $lastEmailChange = $this->latestHistoricalEmailChange($user, User::normaliseEmail($user->email));

        return $lastEmailChange === null || $linked->created_at?->lt($lastEmailChange) !== true;
    }

    /** @param array<array-key, mixed> $claims */
    public function hasMatchingVerifiedClaim(User $user, array $claims): bool
    {
        $email = $claims['email'] ?? null;

        return is_string($email)
            && in_array($claims['email_verified'] ?? null, [true, 'true'], true)
            && User::normaliseEmail($email) === User::normaliseEmail($user->email);
    }

    private function assertedEmail(UserIdentity $linked): ?string
    {
        if ($linked->email_at_link === null || ($linked->link_method === 'legacy_import' && $linked->email_verified_at_link !== true)) {
            return null;
        }

        return User::normaliseEmail($linked->email_at_link);
    }

    /**
     * Retained activity can place an older unasserted link before an address change.
     */
    private function latestHistoricalEmailChange(User $user, string $currentEmail): ?CarbonInterface
    {
        $activities = Activity::query()->forSubject($user)
            ->where('event', 'updated')
            ->whereNotNull('attribute_changes->attributes->email')
            ->latest('id')
            ->cursor();

        foreach ($activities as $activity) {
            $newEmail = data_get($activity->attribute_changes, 'attributes.email');
            $oldEmail = data_get($activity->attribute_changes, 'old.email');
            if (is_string($newEmail) && is_string($oldEmail)
                && User::normaliseEmail($newEmail) === $currentEmail && User::normaliseEmail($oldEmail) !== $currentEmail) {
                return $activity->created_at;
            }
        }

        return null;
    }

    /** @return Builder<UserIdentity> */
    private function identityQuery(AuthenticatedIdentityData $identity): Builder
    {
        return UserIdentity::query()->where('issuer', $identity->issuer)->where('subject', $identity->subject);
    }
}
