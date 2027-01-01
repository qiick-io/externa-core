<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;
use App\Services\Auth\MailboxNotificationService;
use RuntimeException;

/** Save profile changes and notify the exact previous mailbox captured under the account lock. */
final readonly class UpdateProfileAction
{
    public function __construct(private MailboxNotificationService $mailboxNotifications) {}

    /** @param array<string, mixed> $attributes Validated profile fields. */
    public function execute(User $user, array $attributes): void
    {
        $user->getConnection()->transaction(function () use ($user, $attributes): void {
            $current = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $previousEmail = $current->email;

            if (! $current->update($attributes)) {
                throw new RuntimeException('Unable to update the profile.');
            }

            $this->mailboxNotifications->sendChangeNotices($current, $previousEmail);
        });
    }
}
