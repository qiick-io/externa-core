<?php

declare(strict_types=1);

namespace App\Services\Files;

use Illuminate\Validation\ValidationException;

/**
 * Keeps file and folder names to one path segment. Names become ZIP entry names and reach API
 * clients, where a separator or `..` would point outside the target folder.
 */
final class SafeFileNameService
{
    private const string UNSAFE_CHARACTERS = '/[\/\\\\\x00-\x1F\x7F]/';

    /** @throws ValidationException */
    public static function assertAllowed(string $name, string $field): void
    {
        if (self::archiveSegment($name) !== $name) {
            throw ValidationException::withMessages([
                $field => [__('The name cannot contain slashes or control characters, or be "." or "..".')],
            ]);
        }
    }

    /** The name as one ZIP path segment; files stored by earlier releases can still have unsafe names. */
    public static function archiveSegment(string $name): string
    {
        $segment = (string) preg_replace(self::UNSAFE_CHARACTERS, '_', $name);

        return in_array(trim($segment), ['', '.', '..'], true) ? '_' : $segment;
    }
}
