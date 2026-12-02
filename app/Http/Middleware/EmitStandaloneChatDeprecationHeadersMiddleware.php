<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Chat;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mark the standalone chat endpoints as deprecated in 1.6 and removed in 2.0.
 *
 * Emits `Deprecation` (RFC 9745), `Sunset` (RFC 8594) and `Link rel=deprecation` on the hub
 * endpoints and on every endpoint bound to a direct chat. Endpoints bound to an item thread
 * stay unmarked: item comment threads are not deprecated, they only share the `/chat/{chat}`
 * routes. The dates follow the 1.6.0 release instant used for the other 1.6 deprecations
 * ({@see EmitBigintUserIdDeprecationHeadersMiddleware}), so the release checklist moves both.
 */
final class EmitStandaloneChatDeprecationHeadersMiddleware
{
    public const string DEPRECATION_DOCS_URL = 'https://docs.qiick.io/externa/upgrade#standalone-chat';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $boundChat = $request->route('chat');

        if ($boundChat instanceof Chat && ! $boundChat->isDirect()) {
            return $response;
        }

        $response->headers->set('Deprecation', '@'.EmitBigintUserIdDeprecationHeadersMiddleware::DEPRECATION_UNIX);
        $response->headers->set('Sunset', EmitBigintUserIdDeprecationHeadersMiddleware::sunsetHttpDate());
        $response->headers->set('Link', '<'.self::DEPRECATION_DOCS_URL.'>; rel="deprecation"');

        return $response;
    }
}
