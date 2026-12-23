<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use Throwable;

/** Notify a newly provisioned user without undoing account creation when mail is unavailable. */
final class SendProvisionedUserVerificationAction
{
    public function execute(User $user): void
    {
        if (! $user->is_active) {
            return;
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
