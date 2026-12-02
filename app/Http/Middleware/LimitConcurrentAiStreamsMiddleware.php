<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cap how many AI assistant responses one user can stream at the same time.
 *
 * The `ai` rate limiter counts requests per minute, but each stream holds a PHP worker for the
 * whole tool loop (`AiChatController` lifts the time limit), so one user could still occupy up to
 * that many workers at once. Each stream takes one of N per-user cache lock slots and answers 429
 * when all are taken. The slot is released once the response has been sent (`terminate`); a
 * worker killed mid-stream leaves its slot until the lock expires, matching the 600s
 * fastcgi_read_timeout that already bounds a stream.
 */
final class LimitConcurrentAiStreamsMiddleware
{
    public const int SLOT_TTL_SECONDS = 600;

    private const string SLOT_ATTRIBUTE = 'ai_stream_slot';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $maximumConcurrentStreams = (int) config('ai.max_concurrent_streams_per_user');
        $userId = $request->user()?->getAuthIdentifier();

        if ($maximumConcurrentStreams <= 0 || $userId === null) {
            return $next($request);
        }

        for ($slotNumber = 0; $slotNumber < $maximumConcurrentStreams; $slotNumber++) {
            $streamSlot = Cache::lock("ai-stream:{$userId}:{$slotNumber}", self::SLOT_TTL_SECONDS);

            if ($streamSlot->get()) {
                $request->attributes->set(self::SLOT_ATTRIBUTE, $streamSlot);

                return $next($request);
            }
        }

        abort(Response::HTTP_TOO_MANY_REQUESTS, 'Too many AI responses are streaming at once. Wait for one to finish.');
    }

    public function terminate(Request $request, Response $response): void
    {
        $streamSlot = $request->attributes->get(self::SLOT_ATTRIBUTE);

        if ($streamSlot instanceof Lock) {
            $streamSlot->release();
        }
    }
}
