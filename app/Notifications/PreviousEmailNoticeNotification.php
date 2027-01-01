<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Alert the previous mailbox without disclosing the replacement address. */
final class PreviousEmailNoticeNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Your account email address was changed'))
            ->line(__('An administrator changed the email address on your account.'))
            ->line(__('Contact your administrator if you did not expect this change.'));
    }
}
