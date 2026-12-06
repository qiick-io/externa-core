<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates profile name, email, username, locale and timezone for the signed-in user.
 */
class ProfileUpdateRequest extends FormRequest
{
    use ProfileValidationRules;

    /**
     * Apply shared profile validation rules for the current user id.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $user = $this->user();
        $postedUsername = $this->input('username');
        $isUsernameChanging = $this->isUsernameChanging(
            is_string($postedUsername) ? $postedUsername : null,
            $user?->username,
        );

        return $this->profileRules($user?->id, $isUsernameChanging, $user?->username);
    }

    /**
     * Canonicalize email before unique checks. Username is normalised only when it changes,
     * so a legacy stored value is not rewritten on an unrelated save.
     */
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => User::normaliseEmail($email)]);
        }

        $username = $this->input('username');
        $user = $this->user();

        if (
            is_string($username)
            && $user instanceof User
            && $this->isUsernameChanging($username, $user->username)
        ) {
            $this->merge(['username' => User::normalizeUsername($username)]);
        }
    }
}
