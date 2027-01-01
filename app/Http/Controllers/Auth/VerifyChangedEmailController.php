<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Ask the mailbox owner to confirm before applying the signed address verification. */
final class VerifyChangedEmailController
{
    public function __invoke(Request $request, User $user, ?string $version = null): Response|RedirectResponse
    {
        abort_unless($user->is_active && $user->email_change_version === $version, 403);

        if (! $request->isMethod('POST')) {
            return Inertia::render('auth/verify-email', ['isConfirmingAddress' => true]);
        }

        if (! $user->hasVerifiedEmail()) {
            abort_unless($user->markEmailAsVerified(), 403);
        }

        return to_route('login')->with('status', __('Your email address has been verified.'));
    }
}
