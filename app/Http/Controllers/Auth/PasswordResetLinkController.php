<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Jobs\SendPasswordResetLinkJob;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

/**
 * Answers every reset request the same way: known, unknown and throttled addresses
 * must not differ in message, status or response time.
 */
class PasswordResetLinkController extends FortifyPasswordResetLinkController
{
    /**
     * Queue the reset link and confirm the request without looking up the account.
     */
    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        $email = (string) $request->string(Fortify::email());

        SendPasswordResetLinkJob::dispatch(
            config('fortify.lowercase_usernames') ? Str::lower($email) : $email,
            App::getLocale(),
        );

        return app(SuccessfulPasswordResetLinkRequestResponse::class, ['status' => Password::RESET_LINK_SENT]);
    }
}
