<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Http\RedirectResponse;

/** Verify the mailbox authorized by the signed, version-bound change link. */
final class VerifyChangedEmailController
{
    public function __invoke(User $user, string $version): RedirectResponse
    {
        abort_unless($user->is_active && $user->email_change_version === $version, 403);

        if (! $user->hasVerifiedEmail()) {
            abort_unless($user->markEmailAsVerified(), 403);
        }

        return to_route('login')->with('status', __('Your email address has been verified.'));
    }
}
