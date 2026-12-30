<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\RoleEnum;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Keeps the names of built-in roles out of reach: a role that takes one would be treated as the built-in role. */
final class UnreservedRoleNameRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && RoleEnum::isReservedName($value)) {
            $fail('This name is reserved for a built-in role.')->translate();
        }
    }
}
