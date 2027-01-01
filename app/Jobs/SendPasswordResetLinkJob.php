<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Traits\Localizable;
use Laravel\Fortify\Fortify;

/**
 * Look up the account and mail its reset link outside the request, so the response
 * time does not tell whether the address has an account.
 *
 * Encrypted because the payload holds whatever address a visitor typed.
 */
class SendPasswordResetLinkJob implements ShouldBeEncrypted, ShouldQueue
{
    use Localizable;
    use Queueable;

    private const RETRY_MARGIN_SECONDS = 30;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public readonly string $email,
        public readonly string $requestLocale,
    ) {}

    /**
     * A failed delivery leaves its token behind, and the broker sends no new link until the throttle ends.
     */
    public function backoff(): int
    {
        return (int) config('auth.passwords.'.config('fortify.passwords').'.throttle') + self::RETRY_MARGIN_SECONDS;
    }

    public function handle(): void
    {
        $this->withLocale($this->requestLocale, fn (): string => Password::broker(config('fortify.passwords'))
            ->sendResetLink([
                Fortify::email() => $this->email,
                static fn (Builder $query) => $query->whereNotNull('email_verified_at')->whereNotNull('email_ownership_verified_at'),
            ]));
    }
}
