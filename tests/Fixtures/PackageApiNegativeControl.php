<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\App;
use Qiick\Access\EffectivePermissionResolver;
use Qiick\Oidc\Services\SsoLoginAuthorizationService as OidcAuthorization;

// Parsed by PublicPackageApiArchitectureTest to verify method detection.
return static function (?OidcAuthorization $authorization, Authenticatable $user): void {
    $authorization?->pullSecondFactor('web', $user);
    app(OidcAuthorization::class)->recordPendingSsoIdentityPromotion('web', $user);

    App::make(OidcAuthorization::class)->pullCallbackLogin('web', $user);
    App::make(OidcAuthorization::class)->recordSecondFactor('web', $user);
    $resolver = App::get(EffectivePermissionResolver::class);
    $resolver->isAccountActive($user);
    App::makeWith(parameters: [], abstract: EffectivePermissionResolver::class)->hasEffectiveSuperAdminAssignment($user);
    App::build(EffectivePermissionResolver::class)->cachedVerdictCount($user);
};
