<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\Auth\RevokeRecoveredAccountAccessAction;
use App\Models\User;
use RuntimeException;

/** Apply an administrator's password reset only together with the revocation of prior access. */
final readonly class SetUserPasswordByAdministratorAction
{
    public function __construct(private RevokeRecoveredAccountAccessAction $recoveredAccess) {}

    /** @param array<string, mixed> $attributes Validated user attributes including the new password. */
    public function execute(User $user, ?User $actor, array $attributes): void
    {
        $user->getConnection()->transaction(function () use ($user, $actor, $attributes): void {
            $current = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $this->recoveredAccess->execute($current, 'had their password set by an administrator', $actor);

            if (! $current->update($attributes)) {
                throw new RuntimeException('Unable to set the account password.');
            }

            $user->setRawAttributes($current->getAttributes(), sync: true);
        });
    }
}
