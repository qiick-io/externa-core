<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Notifications\PreviousEmailNoticeNotification;
use App\Notifications\VerifyChangedEmailNotification;
use Illuminate\Support\Facades\Notification;

/** Queue verification for the current mailbox and alert the previous mailbox after an address change. */
final class MailboxNotificationService
{
    public function sendVerification(User $user): void
    {
        Notification::route('mail', $user->email)->notify(
            (new VerifyChangedEmailNotification($user->id, $user->email_change_version))
                ->locale($user->locale)->afterCommit(),
        );
    }

    public function sendChangeNotices(User $user, string $previousEmail): void
    {
        if (User::normaliseEmail($previousEmail) === User::normaliseEmail($user->email)) {
            return;
        }

        Notification::route('mail', $previousEmail)->notify(
            (new PreviousEmailNoticeNotification)->locale($user->locale)->afterCommit(),
        );
        $this->sendVerification($user);
    }
}
