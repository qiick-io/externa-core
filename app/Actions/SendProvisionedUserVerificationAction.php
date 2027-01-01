<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\Auth\MailboxNotificationService;
use Throwable;

/** Notify a newly provisioned user without undoing account creation when mail is unavailable. */
final class SendProvisionedUserVerificationAction
{
    public function __construct(private readonly MailboxNotificationService $mailboxNotifications) {}

    public function execute(User $user): void
    {
        if (! $user->is_active) {
            return;
        }

        try {
            $this->mailboxNotifications->sendVerification($user);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
