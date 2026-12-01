<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\User;

/**
 * Validates the email in its stored form (users standard: lower-cased and trimmed).
 *
 * The `unique:users,email` rule compares exactly on PostgreSQL. Without this step
 * `Mario@x.it` would pass validation next to a stored `mario@x.it` and then fail on
 * the case-insensitive unique index with a server error instead of a field error.
 */
trait NormalisesEmailInputTrait
{
    protected function prepareForValidation(): void
    {
        $email = $this->input('email');

        if (is_string($email)) {
            $this->merge(['email' => User::normaliseEmail($email)]);
        }
    }
}
