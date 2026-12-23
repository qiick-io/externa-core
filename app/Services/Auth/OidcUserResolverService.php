<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\RoleEnum;
use App\Models\Role;
use App\Models\User;
use App\Services\Settings\Project\ProjectSecuritySettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * Links or (optionally) JIT-provisions local users from an OIDC identity.
 */
class OidcUserResolverService
{
    public function __construct(
        private readonly ProjectSecuritySettingsService $securitySettings,
    ) {}

    public function resolve(SocialiteUser $socialiteUser): User
    {
        $sub = trim((string) $socialiteUser->getId());
        $email = strtolower(trim((string) $socialiteUser->getEmail()));

        if ($sub === '') {
            throw ValidationException::withMessages([
                'email' => __('SSO login failed: missing subject claim.'),
            ]);
        }

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'email' => __('SSO login failed: missing email claim.'),
            ]);
        }

        if (! $this->hasVerifiedProviderEmail($socialiteUser)) {
            throw ValidationException::withMessages([
                'email' => __('SSO login requires a verified email from the identity provider.'),
            ]);
        }

        $linkedUser = User::query()->where('oidc_sub', $sub)->value('id');
        if ($linkedUser !== null) {
            return DB::transaction(function () use ($linkedUser, $sub, $email): User {
                $user = User::query()->whereKey($linkedUser)->lockForUpdate()->first();
                if ($user === null || $user->oidc_sub !== $sub || ! User::isSameMailbox($user->email, $email)) {
                    throw ValidationException::withMessages([
                        'email' => __('SSO cannot link this account automatically. Sign in with your password or contact an administrator.'),
                    ]);
                }

                $this->assertActive($user);
                $user->forceFill(['oidc_email_at_link' => $email])->save();

                return $user;
            }, 3);
        }

        $byEmail = DB::transaction(fn (): ?User => $this->linkExistingUser($email, $sub));
        if ($byEmail !== null) {
            return $byEmail;
        }

        if (! $this->securitySettings->isOidcJitProvisioningEnabled()) {
            throw ValidationException::withMessages([
                'email' => __('No local account matches this SSO email. Ask an admin to create your user first.'),
            ]);
        }

        $this->assertAllowedDomain($email);

        $name = trim((string) ($socialiteUser->getName() ?: ''));
        [$first, $last] = $this->splitName($name, $email);

        $user = User::query()->forceCreate([
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
            'password' => null,
            'oidc_sub' => $sub,
            'oidc_email_at_link' => $email,
            'is_active' => true,
        ]);

        $user->forceFill(['email_verified_at' => now()])->save();

        $this->assignDefaultRole($user);

        return $user;
    }

    /**
     * Lock the account so its email and eligibility cannot change while it is linked.
     */
    private function linkExistingUser(string $email, string $sub): ?User
    {
        $user = User::query()->where('email', $email)->lockForUpdate()->first();

        if ($user === null) {
            return null;
        }

        $this->assertActive($user);

        if (! User::isSameMailbox($user->email, $email)) {
            return null;
        }

        if ($user->oidc_sub === $sub) {
            $user->forceFill(['oidc_email_at_link' => $email])->save();

            return $user;
        }

        if ($user->oidc_sub !== null && $user->oidc_sub !== '') {
            throw ValidationException::withMessages([
                'email' => __('This account is already linked to a different SSO identity.'),
            ]);
        }

        // Legacy email_verified_at also includes registrations where verification was disabled.
        if (! $user->is_sso_auto_link_allowed) {
            throw ValidationException::withMessages([
                'email' => __('SSO cannot link this account automatically. Sign in with your password or contact an administrator.'),
            ]);
        }

        $user->forceFill(['oidc_sub' => $sub, 'oidc_email_at_link' => $email])->save();

        return $user;
    }

    /**
     * Read the provider assertion from the validated Socialite response.
     */
    public function hasVerifiedProviderEmail(SocialiteUser $socialiteUser): bool
    {
        $raw = method_exists($socialiteUser, 'getRaw')
            ? $socialiteUser->getRaw()
            : (is_array($socialiteUser->user ?? null) ? $socialiteUser->user : []);

        $flag = $raw['email_verified'] ?? null;

        if (is_bool($flag)) {
            return $flag;
        }

        if (is_string($flag)) {
            return filter_var($flag, FILTER_VALIDATE_BOOLEAN);
        }

        // Some IdPs omit email_verified when email is authoritative; refuse by default.
        return false;
    }

    private function assertActive(User $user): User
    {
        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => __('This account is inactive.'),
            ]);
        }

        return $user;
    }

    private function assertAllowedDomain(string $email): void
    {
        $domains = $this->securitySettings->allowedDomains();
        if ($domains === []) {
            return;
        }

        $at = strrpos($email, '@');
        $domain = $at === false ? null : substr($email, $at + 1);

        if ($domain === null || $domain === '' || ! in_array($domain, $domains, true)) {
            throw ValidationException::withMessages([
                'email' => __('Registration is restricted to allowed email domains.'),
            ]);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitName(string $name, string $email): array
    {
        if ($name !== '') {
            $parts = preg_split('/\s+/', $name, 2) ?: [];
            $first = $parts[0] ?? 'User';
            $last = $parts[1] ?? $first;

            return [$first, $last];
        }

        $local = Str::before($email, '@') ?: 'user';

        return [$local, $local];
    }

    private function assignDefaultRole(User $user): void
    {
        $roleName = $this->securitySettings->defaultUserRole();
        if ($roleName === null) {
            return;
        }

        $role = Role::query()
            ->where('name', $roleName)
            ->where('guard_name', config('auth.defaults.guard', 'web'))
            ->where('is_assignable', true)
            ->where('name', '!=', RoleEnum::SuperAdmin->value)
            ->first();

        if ($role !== null) {
            $user->assignRole($role);
        }
    }
}
