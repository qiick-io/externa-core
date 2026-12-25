<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * OAuth for MCP is on but Passport cannot sign or verify tokens (keys missing or unusable).
 * Surfaces as HTTP 503 with a clear message, never a 500 from league/oauth2-server.
 */
final class MissingPassportKeysException extends RuntimeException
{
    public static function make(): self
    {
        return new self(
            __('OAuth is not available on this server right now. Please contact its administrator.'),
        );
    }
}
