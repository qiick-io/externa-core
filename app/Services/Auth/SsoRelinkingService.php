<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Actions\Auth\RevokeRecoveredAccountAccessAction;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Qiick\Oidc\Events\OidcIdentityLinkedEvent;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\SsoOnlyModeService;

/**
 * Links an identity from authenticated account settings or operator recovery.
 */
final class SsoRelinkingService
{
    private const string SETTINGS = 'auth.sso_relink';

    private const int LINK_MINUTES = 5;

    public function __construct(private readonly RevokeRecoveredAccountAccessAction $recoveredAccess) {}

    public function canStartSettingsLink(User $user, string $issuer): bool
    {
        return ! app(SsoOnlyModeService::class)->isActive() && $this->canLink($user, $issuer);
    }

    public function startSettingsLink(Request $request, User $user, string $issuer, string $clientId): void
    {
        abort_unless($this->canStartSettingsLink($user, $issuer), 403);

        $request->session()->put(self::SETTINGS, [
            'userId' => $user->id,
            'version' => $user->email_change_version,
            'issuer' => $issuer,
            'clientId' => $clientId,
            'expiresAt' => now()->addMinutes(self::LINK_MINUTES)->getTimestamp(),
        ]);
    }

    /** Returns null when this browser did not request linking from settings. */
    public function completeSettingsLink(Request $request, User $actor, string $issuer, string $clientId, string $subject, ?string $email): ?bool
    {
        $state = $request->session()->pull(self::SETTINGS);
        if (! is_array($state)) {
            return null;
        }

        if (($state['userId'] ?? null) !== $actor->id
            || ($state['version'] ?? null) !== $actor->email_change_version
            || ($state['issuer'] ?? null) !== $issuer
            || ($state['clientId'] ?? null) !== $clientId
            || ! is_int($state['expiresAt'] ?? null) || $state['expiresAt'] <= now()->getTimestamp()
            || $email === null || ! $this->matchesEmail($actor, $email)
            || ! $this->canStartSettingsLink($actor, $issuer)) {
            return false;
        }

        return $this->link($actor, $issuer, $subject, $email);
    }

    /**
     * The deployment administrator obtains the subject from the configured provider's directory.
     * The local address and provider account must have been checked before running the command.
     */
    public function linkByAdministrator(User $user, string $issuer, string $subject): bool
    {
        return $this->link($user, $issuer, $subject, $user->email, isOperatorRecovery: true);
    }

    private function link(User $user, string $issuer, string $subject, string $email, bool $isOperatorRecovery = false): bool
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || $subject === '' || strlen($subject) > 255
            || preg_match('/[\x00-\x1f\x7f]/', $subject) === 1) {
            return false;
        }

        try {
            return $user->getConnection()->transaction(function () use ($user, $issuer, $subject, $email, $isOperatorRecovery): bool {
                $current = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();
                if ($current === null || $current->email_change_version !== $user->email_change_version
                    || ! $this->matchesEmail($current, $email)
                    || ! $this->canLink($current, $issuer)
                    || UserIdentity::query()->where('issuer', $issuer)->where('subject', $subject)->exists()) {
                    return false;
                }

                $identity = $current->ssoIdentities()->create([
                    'issuer' => $issuer,
                    'subject' => $subject,
                    'email_at_link' => User::normaliseEmail($email),
                    'email_verified_at_link' => true,
                    'link_method' => 'confirmed_email',
                ]);
                if ($isOperatorRecovery) {
                    $this->recoveredAccess->execute($current, 'had their SSO access restored by an operator');
                }

                event(new OidcIdentityLinkedEvent($identity->public_id));

                return true;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    private function canLink(User $user, string $issuer): bool
    {
        return $user->is_active && $user->hasVerifiedEmail() && ! $user->is_email_change_pending
            && ! $user->ssoIdentities()->where('issuer', $issuer)->exists();
    }

    private function matchesEmail(User $user, string $email): bool
    {
        return mb_strtolower(trim($user->email)) === mb_strtolower(trim($email));
    }
}
