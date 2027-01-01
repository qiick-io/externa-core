<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Actions\RevokeUnprovenUserCredentialsAction;
use App\Models\User;
use App\Services\Auth\MailboxNotificationService;

/** Saves the profile and retires factors enrolled for a different mailbox. */
final readonly class UpdateOwnProfileAction
{
    public function __construct(
        private RevokeUnprovenUserCredentialsAction $revokeCredentials,
        private MailboxNotificationService $mailboxNotifications,
    ) {}

    /**
     * The caller ensures the email change is authorized by the account owner.
     *
     * @param  array<string, mixed>  $attributes
     * @return bool Whether the locale cookie needs to be updated
     */
    public function execute(User $user, array $attributes): bool
    {
        // A request that kept the current address did not authorize an email change.
        if (($attributes['email'] ?? null) === $user->email) {
            unset($attributes['email']);
        }

        return $user->getConnection()->transaction(function () use ($user, $attributes): bool {
            $lockedUser = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $previousEmail = $lockedUser->email;
            $lockedUser->fill($attributes);
            $isLocaleChanging = $lockedUser->isDirty('locale');

            if ($lockedUser->isDirty('email')) {
                $this->revokeCredentials->execute($lockedUser, shouldRevokeApiCredentials: false, shouldRevokeTotp: true);
            } else {
                $lockedUser->save();
            }

            $user->setRawAttributes($lockedUser->getAttributes(), sync: true);
            $this->mailboxNotifications->sendChangeNotices($lockedUser, $previousEmail);

            return $isLocaleChanging;
        });
    }
}
