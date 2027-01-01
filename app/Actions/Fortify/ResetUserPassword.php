<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Actions\Auth\RevokePreviousEmailFactorsAction;
use App\Actions\Auth\RevokeRecoveredAccountAccessAction;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Services\Auth\AccountEmailHistoryService;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

/**
 * Fortify action that resets a user's password from validated input.
 */
class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $user->getConnection()->transaction(function () use ($user, $input): void {
            $current = $user->newQuery()->whereKey($user->getKey())->lockForUpdate()->first();
            $broker = Password::broker(config('fortify.passwords'));

            if ($current === null || $current->email !== $user->email || ! $current->hasVerifiedEmail()
                || ! $broker->tokenExists($current, $input['token'])) {
                throw ValidationException::withMessages(['email' => __(Password::INVALID_TOKEN)]);
            }

            app(AccountEmailHistoryService::class)->forgetStaleSsoLink($current);
            app(RevokePreviousEmailFactorsAction::class)->execute($current);
            if (! $current->forceFill([
                'password' => $input['password'],
            ])->save()) {
                throw ValidationException::withMessages(['email' => __(Password::INVALID_TOKEN)]);
            }

            app(RevokeRecoveredAccountAccessAction::class)->execute($current, 'reset their password by email');
            $broker->deleteToken($current);
            $user->refresh();
        });
    }
}
