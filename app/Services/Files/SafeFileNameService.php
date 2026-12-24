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

    private const string NOT_PORTABLE_CHARACTERS = '/[\/\\\\\x00-\x1F\x7F:*?"<>|]/';

    private const string WINDOWS_DEVICE_NAME = '/^(con|prn|aux|nul|conin\$|conout\$|(com|lpt)([0-9]|\x{00B9}|\x{00B2}|\x{00B3}))\s*(\.|$)/iu';

    /** @throws ValidationException */
    public static function assertAllowed(string $name, string $field): void
    {
        if (preg_match(self::UNSAFE_CHARACTERS, $name) === 1 || in_array(trim($name), ['', '.', '..'], true)) {
            throw ValidationException::withMessages([
                $field => [__('The name cannot contain slashes or control characters, or be "." or "..".')],
            ]);
        }
    }

    /**
     * The name as one ZIP path segment that every system extracts to that name. Windows reads a colon
     * as a drive or a file stream, drops trailing dots and spaces, and reserves device names.
     */
    public static function archiveSegment(string $name): string
    {
        $segment = rtrim((string) preg_replace(self::NOT_PORTABLE_CHARACTERS, '_', $name), ' .');

        if (trim($segment) === '') {
            return '_';
        }

        return preg_match(self::WINDOWS_DEVICE_NAME, $segment) === 1 ? '_'.$segment : $segment;
    }
}
