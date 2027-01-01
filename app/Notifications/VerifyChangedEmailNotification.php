<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\URL;

/** Deliver proof of the specific address change without requiring the recipient to sign in. */
final class VerifyChangedEmailNotification extends VerifyEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const int DEFAULT_EXPIRY_MINUTES = 60;

    public function __construct(private readonly int $userId, private readonly string $version) {}

    protected function verificationUrl($notifiable): string
    {
        return URL::temporarySignedRoute(
            'verification.changed-email',
            now()->addMinutes(config()->integer('auth.verification.expire', self::DEFAULT_EXPIRY_MINUTES)),
            ['user' => $this->userId, 'version' => $this->version],
        );
    }
}
