<?php

declare(strict_types=1);

namespace App\Actions\Users;

use App\Models\User;
use App\Services\Auth\MailboxNotificationService;
use RuntimeException;

/** Persist administrative changes and notify each mailbox after a real address change commits. */
final readonly class UpdateUserByAdministratorAction
{
    public function __construct(
        private SetUserPasswordByAdministratorAction $setPassword,
        private MailboxNotificationService $mailboxNotifications,
    ) {}

    /** @param array<string, mixed> $attributes Validated administrative account fields. */
    public function execute(User $user, ?User $actor, array $attributes): void
    {
        $user->getConnection()->transaction(function () use ($user, $actor, $attributes): void {
            $current = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $previousEmail = $current->email;

            if (isset($attributes['password'])) {
                $this->setPassword->execute($current, $actor, $attributes);
            } elseif (! $current->update($attributes)) {
                throw new RuntimeException('Unable to update the account.');
            }

            $user->setRawAttributes($current->getAttributes(), sync: true);

            $this->mailboxNotifications->sendChangeNotices($current, $previousEmail);
        });
    }
}
