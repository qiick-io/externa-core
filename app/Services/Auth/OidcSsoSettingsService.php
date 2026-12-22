<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Services\Settings\Project\ProjectSecuritySettingsService;
use Qiick\Oidc\Contracts\SsoSettingsContract;

/**
 * The SSO switches of qiick/laravel-oidc, read from Settings → Authentication & Security.
 *
 * isEnabled() is the administrator's switch alone, not "configured and usable", so `oidc:check`
 * can report an enabled but incomplete setup. It also gates the package's scheduled pruning of
 * logout revocations. A failing settings store throws, which the package treats as SSO-only.
 */
final readonly class OidcSsoSettingsService implements SsoSettingsContract
{
    public function __construct(private ProjectSecuritySettingsService $securitySettings) {}

    public function isEnabled(): bool
    {
        return $this->securitySettings->isOidcEnabled();
    }

    public function isUserProvisioningEnabled(): bool
    {
        return $this->securitySettings->isOidcJitProvisioningEnabled();
    }

    public function isAutoLinkEnabled(): bool
    {
        return $this->securitySettings->isOidcAutoLinkEnabled();
    }

    public function isSsoOnlyEnabled(): bool
    {
        return $this->securitySettings->isOidcOnlyEnabled();
    }

    /** Externa registers no front-channel logout route. */
    public function isFrontChannelLogoutEnabled(): bool
    {
        return false;
    }
}
