<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\Files\SafeFileNameService;
use App\Services\Security\PlainTextSanitizerService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Refuses a download name that is not one path segment, before a request changes anything. */
final class SafeDownloadNameRule implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // HTML tags are removed before the name is stored, so the slash of a closing tag does not count.
        $storedName = is_string($value) ? PlainTextSanitizerService::sanitize($value) : null;

        if ($storedName !== null && $storedName !== '') {
            SafeFileNameService::assertAllowed($storedName, $attribute);
        }
    }
}
