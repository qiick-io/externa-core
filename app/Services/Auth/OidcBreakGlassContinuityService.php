<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Passkey;
use Qiick\Oidc\Services\SsoOnlyModeService;

/**
 * Keeps at least one break-glass super-admin while SSO-only mode is active (#828).
 *
 * Disabling the last confirmed TOTP, deleting the last passkey that still qualifies,
 * removing the super-admin role, or deactivating/deleting that account would lock the
 * install out when the IdP is down. Refuses those changes with a validation error.
 */
final readonly class OidcBreakGlassContinuityService
{
    public function __construct(
        private SsoOnlyModeService $ssoOnlyMode,
        private OidcBreakGlassPolicyService $breakGlassPolicy,
    ) {}

    /**
     * Preserve the existing TOTP when it is the last SSO-only password fallback.
     */
    public function isLastPasswordBreakGlassAccount(User $user): bool
    {
        return $this->ssoOnlyMode->isActive()
            && $user->password !== null
            && $user->hasEnabledTwoFactorAuthentication()
            && $this->breakGlassPolicy->isBreakGlassAccount($user)
            && ! User::query()->where('is_active', true)->whereNotNull('password')
                ->whereKeyNot($user->getKey())->role(RoleEnum::SuperAdmin->value)
                ->get()->contains(fn (User $candidate): bool => $candidate->hasEnabledTwoFactorAuthentication());
    }

    /**
     * @throws ValidationException when this would remove the last break-glass account
     */
    public function assertCanDisableTwoFactor(User $user): void
    {
        $this->assertSoleBreakGlassWouldStillQualify(
            $user,
            fn (User $candidate): bool => $candidate->canSignInWithPasskey() && $candidate->hasPasskeysEnabled(),
        );
    }

    /**
     * @throws ValidationException when this would remove the last break-glass account
     */
    public function assertCanDestroyPasskey(User $user, Passkey $passkey): void
    {
        $remainingPasskeys = $user->passkeys()->whereKeyNot($passkey->getKey())->count();

        $this->assertSoleBreakGlassWouldStillQualify(
            $user,
            fn (User $candidate): bool => ($candidate->password !== null && $candidate->hasEnabledTwoFactorAuthentication())
                || ($candidate->canSignInWithPasskey() && $remainingPasskeys > 0),
        );
    }

    /** The password path must remain usable when recovery withdraws passkey sign-in. */
    public function assertCanRevokePasskeyAccess(User $user, bool $hasUsablePasswordAfterChange, bool $shouldKeepTotp = true): void
    {
        $this->assertSoleBreakGlassWouldStillQualify(
            $user,
            fn (User $candidate): bool => $shouldKeepTotp && $hasUsablePasswordAfterChange && $candidate->hasEnabledTwoFactorAuthentication(),
        );
    }

    /**
     * @param  list<int|string>  $roleIds  role ids after the sync (empty = no roles)
     *
     * @throws ValidationException when this would remove the last break-glass account
     */
    public function assertCanSyncRoles(User $user, array $roleIds): void
    {
        $keepsSuperAdmin = Role::query()
            ->where('name', RoleEnum::SuperAdmin->value)
            ->whereIn('id', $roleIds)
            ->exists();

        $this->assertSoleBreakGlassWouldStillQualify(
            $user,
            fn (): bool => $keepsSuperAdmin,
            'role_ids',
        );
    }

    /**
     * @throws ValidationException when this would remove the last break-glass account
     */
    public function assertCanDeactivateOrDelete(User $user): void
    {
        $this->assertSoleBreakGlassWouldStillQualify($user, fn (): bool => false, 'is_active');
    }

    /**
     * Runs a change and refuses it when it took away the last break-glass account. The caller owns
     * the transaction that locks the active users, and the exception rolls it back.
     *
     * @param  callable(): mixed  $change
     *
     * @throws ValidationException
     */
    public function preserveBreakGlassAccount(callable $change, string $errorField): void
    {
        $hadBreakGlass = $this->ssoOnlyMode->isActive() && $this->hasBreakGlassAccount($this->activeSuperAdmins());
        $change();

        if ($hadBreakGlass && ! $this->hasBreakGlassAccount($this->activeSuperAdmins())) {
            $this->refuse($errorField);
        }
    }

    /** @return Builder<User> */
    private function activeSuperAdmins(): Builder
    {
        return User::query()->where('is_active', true)->role(RoleEnum::SuperAdmin->value)->orderBy('id');
    }

    /** @param Builder<User> $superAdmins */
    private function hasBreakGlassAccount(Builder $superAdmins): bool
    {
        return $superAdmins->get()->contains(fn (User $candidate): bool => $this->breakGlassPolicy->isBreakGlassAccount($candidate));
    }

    /** @throws ValidationException */
    private function refuse(string $errorField): never
    {
        throw ValidationException::withMessages([
            $errorField => __('SSO-only mode needs an active super-admin with confirmed two-factor authentication or a passkey.'),
        ]);
    }

    /**
     * @param  callable(User): bool  $wouldStillQualify  whether `$user` would still be break-glass after the change
     *
     * @throws ValidationException
     */
    private function assertSoleBreakGlassWouldStillQualify(
        User $user,
        callable $wouldStillQualify,
        string $errorField = 'email',
    ): void {
        if (! $this->ssoOnlyMode->isActive() || ! $this->breakGlassPolicy->isBreakGlassAccount($user) || $wouldStillQualify($user)) {
            return;
        }

        if (! $this->hasBreakGlassAccount($this->activeSuperAdmins()->whereKeyNot($user->getKey())->lockForUpdate())) {
            $this->refuse($errorField);
        }
    }
}
