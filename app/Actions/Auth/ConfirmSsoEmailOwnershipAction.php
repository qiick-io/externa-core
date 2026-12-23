<?php

declare(strict_types=1);

namespace App\Actions\Auth;

use App\Models\User;
use App\Services\Auth\OidcEmailOwnershipService;
use RuntimeException;

/**
 * Records proof for the current address and revokes any links that predate it.
 */
final class ConfirmSsoEmailOwnershipAction
{
    public function execute(User $user, ?string $passwordHash = null): bool
    {
        return $user->getConnection()->transaction(function () use ($user, $passwordHash): bool {
            $current = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();

            if ($current === null || $current->email !== $user->email) {
                return false;
            }

            if ($passwordHash === null && $current->hasVerifiedEmail()) {
                return false;
            }

            app(RevokePreviousEmailFactorsAction::class)->execute($current, isSignedVerification: $passwordHash === null);
            $current->forceFill([
                'email_verified_at' => $current->email_verified_at ?? $current->freshTimestamp(),
            ]);

            if ($passwordHash !== null) {
                $current->password = $passwordHash;
            }

            if (! $current->save()) {
                throw new RuntimeException('Unable to record mailbox ownership.');
            }

            app(OidcEmailOwnershipService::class)->revokeStaleLinks($current);
            $user->refresh();

            return true;
        });
    }
}
