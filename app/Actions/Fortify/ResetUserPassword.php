<?php

declare(strict_types=1);

namespace App\Actions\Fortify;

use App\Actions\Auth\ConfirmSsoEmailOwnershipAction;
use App\Concerns\PasswordValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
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

    public function __construct(private readonly ConfirmSsoEmailOwnershipAction $emailOwnership) {}

    /**
     * Validate and reset the user's forgotten password.
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules($user),
        ])->validate();

        if (! $this->emailOwnership->execute($user, Hash::make($input['password']), resetToken: $input['token'])) {
            throw ValidationException::withMessages(['email' => __(Password::INVALID_TOKEN)]);
        }
    }
}
