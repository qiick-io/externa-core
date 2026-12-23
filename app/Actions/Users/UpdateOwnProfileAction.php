<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\RevokeUnprovenUserCredentialsAction;
use App\Models\User;

/** Saves the profile and retires factors enrolled for a different mailbox. */
final readonly class UpdateOwnProfileAction
{
    public function __construct(private RevokeUnprovenUserCredentialsAction $revokeCredentials) {}

    /**
     * The browser has already confirmed the user's identity for an email change.
     *
     * @param  array<string, mixed>  $attributes
     * @return bool Whether the locale cookie needs to be updated
     */
    public function execute(User $user, array $attributes): bool
    {
        // A form that kept the current address did not require email-change confirmation.
        if (($attributes['email'] ?? null) === $user->email) {
            unset($attributes['email']);
        }

        return $user->getConnection()->transaction(function () use ($user, $attributes): bool {
            $lockedUser = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $lockedUser->fill($attributes);
            $isLocaleChanging = $lockedUser->isDirty('locale');

            if ($lockedUser->isDirty('email')) {
                $this->revokeCredentials->execute($lockedUser, shouldRevokeApiCredentials: false, shouldRevokeTotp: true);
            } else {
                $lockedUser->save();
            }

            $user->setRawAttributes($lockedUser->getAttributes(), sync: true);

            return $isLocaleChanging;
        });
    }
}
