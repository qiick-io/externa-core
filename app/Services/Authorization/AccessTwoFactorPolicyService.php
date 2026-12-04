<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Models\User;
use App\Services\Settings\Project\ProjectSecuritySettingsService;
use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Fortify\Features;
use Qiick\Access\Contracts\TwoFactorPolicyContract;

/** Applies Externa's project 2FA requirement to human web sessions. */
final readonly class AccessTwoFactorPolicyService implements TwoFactorPolicyContract
{
    public function __construct(private ProjectSecuritySettingsService $settings) {}

    public function isRequired(Authenticatable $user): bool
    {
        return $user instanceof User && $this->settings->isTwoFactorRequired();
    }

    public function hasUsableFactor(Authenticatable $user): bool
    {
        return $user instanceof User && ($user->hasEnabledTwoFactorAuthentication()
            || (Features::canManagePasskeys() && $user->hasPasskeysEnabled()));
    }

    public function isAnyMethodEnabled(): bool
    {
        return Features::canManageTwoFactorAuthentication();
    }
}
