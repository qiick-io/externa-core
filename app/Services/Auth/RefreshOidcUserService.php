<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Qiick\Oidc\Contracts\UserClaimSynchronizationContract;
use Qiick\Oidc\Data\AuthenticatedIdentityData;

/** Reload local credentials after auto-linking before OIDC starts the session. */
final class RefreshOidcUserService implements UserClaimSynchronizationContract
{
    public function synchronize(Model&Authenticatable $user, AuthenticatedIdentityData $identity): void
    {
        $user->refresh();
    }
}
