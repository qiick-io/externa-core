<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Data\Auth\SsoLinkConfirmationData;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Qiick\Oidc\Events\OidcIdentityLinkedEvent;
use Qiick\Oidc\Models\UserIdentity;
use RuntimeException;

/**
 * Exchanges fresh mailbox proof and a provider assertion for one explicitly approved SSO link.
 */
final class SsoLinkGrantService
{
    private const string SETTINGS = 'auth.sso_link.settings';

    private const string CONFIRMATION = 'auth.sso_link.confirmation';

    private const string CONTINUATION = 'auth.sso_link.continuation';

    private const int CONFIRMATION_MINUTES = 5;

    public function canStartSettingsLink(User $user, string $issuer): bool
    {
        return $user->is_active && $user->email_ownership_proof !== null && ! $user->ssoIdentities()->where('issuer', $issuer)->exists();
    }

    public function startSettingsLink(Request $request, User $user, string $issuer): void
    {
        abort_unless($this->canStartSettingsLink($user, $issuer), 403);

        $request->session()->forget([self::CONFIRMATION, self::CONTINUATION]);
        $request->session()->put(self::SETTINGS, [
            'userId' => $user->id,
            'proof' => $user->email_ownership_proof,
            'expiresAt' => now()->addMinutes(self::CONFIRMATION_MINUTES)->getTimestamp(),
        ]);
    }

    public function stage(Request $request, string $issuer, string $clientId, string $subject, ?string $email): bool
    {
        $request->session()->forget(self::CONFIRMATION);
        $settings = $request->session()->pull(self::SETTINGS);
        $actor = $request->user();
        if ($email === null || ! filter_var($email, FILTER_VALIDATE_EMAIL) || $subject === '' || ! $this->isValidSettingsContext($actor, $settings)) {
            return false;
        }

        $user = $actor instanceof User ? $actor : User::query()->where('email', mb_strtolower(trim($email)))->first();
        if ($user === null || $user->email_ownership_proof === null || ! $user->is_active
            || ! $this->sameEmail($email, $user->email)
            || ($actor === null && $user->sso_link_grant_expires_at?->isFuture() !== true)
            || ! $this->canLinkIdentity($user, $issuer, $subject)) {
            return false;
        }

        $request->session()->put(self::CONFIRMATION, new SsoLinkConfirmationData(
            id: Str::random(48),
            userId: $user->id,
            email: $user->email,
            proof: $user->email_ownership_proof,
            issuer: $issuer,
            clientId: $clientId,
            subject: $subject,
            isSettingsLink: $actor instanceof User,
            expiresAt: now()->addMinutes(self::CONFIRMATION_MINUTES)->getTimestamp(),
        ));

        return true;
    }

    public function pending(Request $request): ?SsoLinkConfirmationData
    {
        $pending = $request->session()->get(self::CONFIRMATION);
        $actor = $request->user();

        return $pending instanceof SsoLinkConfirmationData && $pending->expiresAt > now()->getTimestamp()
            && ($pending->isSettingsLink ? $actor instanceof User && $actor->id === $pending->userId : $actor === null)
            ? $pending : null;
    }

    public function confirm(Request $request, string $issuer, string $clientId): ?SsoLinkConfirmationData
    {
        $pending = $this->pending($request);
        if ($pending === null || $request->input('confirmation') !== $pending->id
            || $pending->issuer !== $issuer || $pending->clientId !== $clientId) {
            return null;
        }

        $request->session()->forget(self::CONFIRMATION);

        try {
            $confirmed = (new User)->getConnection()->transaction(function () use ($pending): ?SsoLinkConfirmationData {
                $user = User::query()->whereKey($pending->userId)->lockForUpdate()->first();
                if ($user === null || ! $user->is_active || $user->email_ownership_proof !== $pending->proof
                    || ! $this->sameEmail($user->email, $pending->email)
                    || (! $pending->isSettingsLink && $user->sso_link_grant_expires_at?->isFuture() !== true)
                    || ! $this->canLinkIdentity($user, $pending->issuer, $pending->subject)) {
                    return null;
                }

                $this->linkIdentity($user, $pending);
                if (! $user->forceFill(['sso_link_grant_expires_at' => null])->save()) {
                    throw new RuntimeException('Unable to consume the SSO link grant.');
                }

                return $pending;
            }, 3);

            if ($confirmed !== null && ! $confirmed->isSettingsLink) {
                $request->session()->put(self::CONTINUATION, $confirmed);
            }

            return $confirmed;
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * The fresh exchange after approval must return the approved provider identity.
     */
    public function canContinueSignIn(Request $request, string $issuer, string $clientId, string $subject): bool
    {
        $confirmed = $request->session()->pull(self::CONTINUATION);

        return ! $confirmed instanceof SsoLinkConfirmationData
            || ($confirmed->expiresAt > now()->getTimestamp() && $confirmed->issuer === $issuer
                && $confirmed->clientId === $clientId && $confirmed->subject === $subject);
    }

    private function isValidSettingsContext(mixed $actor, mixed $settings): bool
    {
        if ($actor === null) {
            return $settings === null;
        }

        return $actor instanceof User && is_array($settings)
            && ($settings['userId'] ?? null) === $actor->id
            && ($settings['proof'] ?? null) === $actor->email_ownership_proof
            && is_int($settings['expiresAt'] ?? null) && $settings['expiresAt'] > now()->getTimestamp();
    }

    private function sameEmail(string $first, string $second): bool
    {
        return mb_strtolower(trim($first)) === mb_strtolower(trim($second));
    }

    private function canLinkIdentity(User $user, string $issuer, string $subject): bool
    {
        return $this->canStartSettingsLink($user, $issuer)
            && ! UserIdentity::query()->where('issuer', $issuer)->where('subject', $subject)->exists();
    }

    private function linkIdentity(User $user, SsoLinkConfirmationData $pending): void
    {
        $identity = $user->ssoIdentities()->create([
            'issuer' => $pending->issuer,
            'subject' => $pending->subject,
            'email_at_link' => User::normaliseEmail($pending->email),
            'email_verified_at_link' => true,
            'link_method' => 'confirmed_email',
        ]);

        event(new OidcIdentityLinkedEvent($identity->public_id));
    }
}
