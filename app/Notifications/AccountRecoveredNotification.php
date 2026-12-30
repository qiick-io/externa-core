<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Warn the account holder through the verified mailbox used when recovery was recorded. */
final class AccountRecoveredNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly bool $hasPendingLegacyKeys = false) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__('Your account was recovered'))
            ->line(__('Account recovery ended your previous sessions and revoked your connected apps and eligible personal API keys.'));
        if ($this->hasPendingLegacyKeys) {
            $message->line(__('Recovery left some legacy API keys active because their ownership had not been reviewed.'));
        }

        return $message->line(__('If you did not expect this recovery, contact your administrator.'));
    }
}
