<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\User;
use Closure;
use Illuminate\Validation\Rules\Unique;

/**
 * Shared username validation for every surface that creates or edits a user.
 *
 * Format rules (3–32, `[a-z0-9._-]`) run only when the username is changing, so a legacy
 * value saved before the fleet regex still lets the person update their name or email.
 * Uniqueness is always case-insensitive on the normalised form, so a write never hits the
 * unique index after the lowercase mutator runs.
 */
trait ValidatesUsernameTrait
{
    /**
     * @return array<int, Unique|Closure|string>
     */
    protected function usernameRules(?int $userId = null, bool $isUsernameChanging = true): array
    {
        if (! $isUsernameChanging) {
            return ['nullable', 'string'];
        }

        return [
            'nullable',
            'string',
            'min:3',
            'max:32',
            'regex:/^[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?$/',
            $this->usernameUniqueRule($userId),
        ];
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

            $exists = User::query()
                ->when($userId !== null, fn ($query) => $query->whereKeyNot($userId))
                ->whereRaw('LOWER(username) = ?', [$normalized])
                ->exists();

            if ($exists) {
                $fail(__('validation.unique', ['attribute' => $attribute]));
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
