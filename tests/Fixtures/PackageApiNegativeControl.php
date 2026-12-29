<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Qiick\Oidc\Services\SsoLoginAuthorizationService as OidcAuthorization;

// Parsed by PublicPackageApiArchitectureTest to verify method detection.
return static function (?OidcAuthorization $authorization, Authenticatable $user): void {
    $authorization?->pullSecondFactor('web', $user);
    app(OidcAuthorization::class)->recordPendingSsoIdentityPromotion('web', $user);
};
