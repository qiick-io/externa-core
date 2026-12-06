<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\User;
use App\Services\Users\UsernameUniquenessService;
use Closure;
use Illuminate\Validation\Rules\Unique;

/**
 * Shared username validation for every surface that creates or edits a user.
 *
 * Format rules (3–32, `[a-z0-9._-]`) run only when the username is changing, so a legacy
 * value saved before the fleet regex still lets the person update their name or email.
 * Uniqueness is always case-insensitive on the normalised form, so a write never hits the
 * unique index after the lowercase mutator runs. A case-only change (`Alice` → `alice`)
 * gets an explicit validation error instead of a silent no-op.
 */
trait ValidatesUsernameTrait
{
    /**
     * @return array<int, Unique|Closure|string>
     */
    protected function usernameRules(
        ?int $userId = null,
        bool $isUsernameChanging = true,
        ?string $storedUsername = null,
    ): array {
        $rules = $isUsernameChanging
            ? [
                ...User::usernameFormatRules(),
                $this->usernameUniqueRule($userId),
            ]
            : ['nullable', 'string'];

        if ($storedUsername !== null) {
            $rules[] = $this->usernameCaseOnlyChangeRule($storedUsername);
        }

        return $rules;
    }

    /**
     * Case-insensitive unique check against the normalised username.
     */
    protected function usernameUniqueRule(?int $userId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($userId): void {
            $normalized = User::normalizeUsername(is_string($value) ? $value : null);

            if ($normalized === null) {
                return;
            }

            if (app(UsernameUniquenessService::class)->isTaken($normalized, $userId)) {
                $fail(__('The :attribute has already been taken.', ['attribute' => $attribute]));
            }
        };
    }

    /**
     * Refuse a casing-only rewrite so the form explains why `Alice` stays `Alice`.
     */
    protected function usernameCaseOnlyChangeRule(string $storedUsername): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($storedUsername): void {
            if (! is_string($value)) {
                return;
            }

            $postedTrimmed = trim($value);

            if (
                $postedTrimmed !== $storedUsername
                && User::normalizeUsername($postedTrimmed) === User::normalizeUsername($storedUsername)
            ) {
                $fail(__('Username casing cannot be changed on its own. Leave it unchanged or pick a different username.'));
            }
        };
    }

    /**
     * Whether the posted username differs from the stored one after normalisation.
     */
    protected function isUsernameChanging(?string $postedUsername, ?string $storedUsername): bool
    {
        return User::normalizeUsername($postedUsername) !== User::normalizeUsername($storedUsername);
    }
}
