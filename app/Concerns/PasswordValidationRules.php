<?php

namespace App\Concerns;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Qiick\Access\Passwords\PasswordPolicyService;

/**
 * Shared password validation rule helpers for Fortify actions.
 */
trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * @param  User|array<string, mixed>  $owner  The account the password is for, or the input that creates it
     * @return array<int, Rule|array<mixed>|string>
     */
    protected function passwordRules(User|array $owner): array
    {
        return ['required', 'string', $this->passwordRuleFor($owner), 'confirmed'];
    }

    /**
     * The password rule with the name, username and email address of the account the password is for.
     *
     * @param  User|array<string, mixed>  $owner  The account, or the input that creates it
     */
    protected function passwordRuleFor(User|array $owner): Password
    {
        if (is_array($owner)) {
            $names = array_filter([$owner['first_name'] ?? null, $owner['last_name'] ?? null], is_string(...));
            $owner = ['name' => implode(' ', $names), 'email' => $owner['email'] ?? null, 'username' => $owner['username'] ?? null];
        }

        $rule = app(PasswordPolicyService::class)->forAccount($owner);
        $email = data_get($owner, 'email');

        // The policy compares the password with the part of the address before the @ only.
        return $rule->rules([...$rule->appliedRules()['customRules'], function (string $attribute, mixed $value, Closure $fail) use ($email): void {
            if (is_string($email) && is_string($value) && mb_strtolower(trim($value)) === mb_strtolower(trim($email))) {
                $fail('access::passwords.context_specific')->translate();
            }
        }]);
    }

    /**
     * Get the validation rules used to validate the current password.
     *
     * @return array<int, Rule|array<mixed>|string>
     */
    protected function currentPasswordRules(): array
    {
        return ['required', 'string', 'current_password'];
    }
}
