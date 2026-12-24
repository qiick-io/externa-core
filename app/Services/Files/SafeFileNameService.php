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
    /**
     * Slashes, control characters, and invisible characters that make a name read as another one
     * (U+202E shows "a\u{202E}gnp.txt" as "atxt.png"). The joiners U+200C and U+200D stay allowed:
     * emoji and several scripts need them.
     */
    private const string UNSAFE_CHARACTERS = '/[\/\\\\\p{Cc}]|(?![\x{200C}\x{200D}])\p{Cf}/u';

    private const string NOT_PORTABLE_CHARACTERS = '/[\/\\\\\x00-\x1F\x7F:*?"<>|]/';

    private const string WINDOWS_DEVICE_NAME = '/^(con|prn|aux|nul|conin\$|conout\$|(com|lpt)([0-9]|\x{00B9}|\x{00B2}|\x{00B3}))\s*(\.|$)/iu';

    /** @throws ValidationException */
    public static function assertAllowed(string $name, string $field): void
    {
        // A name that is not valid UTF-8 makes the match fail, and is refused as well.
        if (preg_match(self::UNSAFE_CHARACTERS, $name) !== 0 || in_array(trim($name), ['', '.', '..'], true)) {
            throw ValidationException::withMessages([
                $field => [__('The name cannot contain slashes, control characters or invisible formatting characters, or be "." or "..".')],
            ]);
        }
    }

    /**
     * A name stored by an earlier release, without slashes, control characters and the invisible
     * characters that disguise its extension.
     */
    public static function displayName(string $name): string
    {
        return (string) preg_replace(self::UNSAFE_CHARACTERS, '_', mb_scrub($name, 'UTF-8'));
    }

    /**
     * The name as one ZIP path segment that every system extracts to that name. Windows reads a colon
     * as a drive or a file stream, drops trailing dots and spaces, and reserves device names.
     */
    public static function archiveSegment(string $name): string
    {
        $segment = rtrim((string) preg_replace(self::NOT_PORTABLE_CHARACTERS, '_', self::displayName($name)), ' .');

        if (trim($segment) === '') {
            return '_';
        }

        return preg_match(self::WINDOWS_DEVICE_NAME, $segment) === 1 ? '_'.$segment : $segment;
    }
}
