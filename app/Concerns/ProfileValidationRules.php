<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Models\User;
use App\Traits\ValidatesUsernameTrait;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Illuminate\Validation\Rules\Unique;

/**
 * Shared profile field validation rules for Fortify registration and updates.
 *
 * Fleet Account → Profile shape: required first_name and email, nullable last_name,
 * optional username, required locale and timezone.
 */
trait ProfileValidationRules
{
    use ValidatesUsernameTrait;

    /**
     * Identity fields shared by registration and Account → Profile.
     *
     * @param  bool  $isUsernameChanging  When false, skip the fleet format/unique rules so a
     *                                    legacy username does not block unrelated profile edits.
     * @return array<string, array<int, Unique|In|ValidationRule|array<mixed>|string|Closure>>
     */
    protected function profileIdentityRules(
        ?int $userId = null,
        bool $isUsernameChanging = true,
        ?string $storedUsername = null,
    ): array {
        return [
            'first_name' => $this->nameRules(),
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => $this->emailRules($userId),
            'username' => $this->usernameRules($userId, $isUsernameChanging, $storedUsername),
        ];
    }

    /**
     * Full Account → Profile rules, including locale and timezone.
     *
     * @return array<string, array<int, Unique|In|ValidationRule|array<mixed>|string|Closure>>
     */
    protected function profileRules(
        ?int $userId = null,
        bool $isUsernameChanging = true,
        ?string $storedUsername = null,
    ): array {
        return [
            ...$this->profileIdentityRules($userId, $isUsernameChanging, $storedUsername),
            'locale' => ['required', 'string', Rule::in(array_keys((array) config('i18n.available_locales', ['en' => 'English'])))],
            'timezone' => ['required', 'string', 'timezone:all'],
        ];
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * @return array<int, Unique|ValidationRule|array<mixed>|string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:255'];
    }

    /**
     * Get the validation rules used to validate user emails.
     *
     * @return array<int, Unique|ValidationRule|array<mixed>|string>
     */
    protected function emailRules(?int $userId = null): array
    {
        return [
            'required',
            'string',
            'email',
            'max:255',
            $userId === null
                ? Rule::unique(User::class)
                : Rule::unique(User::class)->ignore($userId),
        ];
    }
}
