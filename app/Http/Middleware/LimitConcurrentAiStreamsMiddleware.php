<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\Lock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Cap how many AI assistant responses one user can stream at the same time.
 *
 * The `ai` rate limiter counts requests per minute, but each stream holds a PHP worker for the
 * whole tool loop (`AiChatController` lifts the time limit), so one user could still occupy up to
 * that many workers at once. Each stream takes one of N per-user cache lock slots and answers 429
 * when all are taken.
 *
 * A slot is a lease of {@see SLOT_LEASE_SECONDS}: the controller renews it after every stream
 * event ({@see renewStreamSlot()}) and stops the stream when the renewal fails, so a stream never
 * runs on a slot someone else now holds. It is released, owner-checked so a late release never
 * frees another request's slot, on every way out:
 * - when the stream callback returns or throws (the wrapped callback);
 * - in `terminate()` for responses that are not streams (validation errors, 404s);
 * - in a shutdown function when PHP stops on a client disconnect or a fatal error, which skips
 *   both of the above.
 * A killed worker runs none of them; its lease then expires on its own.
 */
final class LimitConcurrentAiStreamsMiddleware
{
    public const int SLOT_LEASE_SECONDS = 300;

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

        $streamSlot = $this->acquireStreamSlot((string) $userId, $maximumConcurrentStreams);

        abort_if(
            $streamSlot === null,
            Response::HTTP_TOO_MANY_REQUESTS,
            'Too many AI responses are streaming at once. Wait for one to finish.',
        );

        $request->attributes->set(self::SLOT_ATTRIBUTE, $streamSlot);
        register_shutdown_function(static fn (): bool => $streamSlot->release());

        $response = $next($request);

        if ($response instanceof StreamedResponse) {
            $streamCallback = $response->getCallback();

            if ($streamCallback !== null) {
                $response->setCallback(static function () use ($streamCallback, $streamSlot): void {
                    try {
                        $streamCallback();
                    } finally {
                        $streamSlot->release();
                    }
                });
            }
        }

        return $response;
    }

    /**
     * Release the slot of a response that is not a stream. A stream's slot belongs to its
     * wrapped callback, which may run after this (Laravel's test client terminates first).
     */
    public function terminate(Request $request, Response $response): void
    {
        if ($response instanceof StreamedResponse) {
            return;
        }

        $streamSlot = $request->attributes->get(self::SLOT_ATTRIBUTE);

        if ($streamSlot instanceof Lock) {
            $streamSlot->release();
        }
    }

    /**
     * Extend the request's slot lease; false when it expired and may belong to another stream.
     * True when no slot is held (cap off, or the route runs without this middleware).
     */
    public static function renewStreamSlot(Request $request): bool
    {
        $streamSlot = $request->attributes->get(self::SLOT_ATTRIBUTE);

        return ! $streamSlot instanceof Lock || $streamSlot->refresh(self::SLOT_LEASE_SECONDS);
    }

    private function acquireStreamSlot(string $userId, int $maximumConcurrentStreams): ?Lock
    {
        for ($slotNumber = 0; $slotNumber < $maximumConcurrentStreams; $slotNumber++) {
            $streamSlot = Cache::lock("ai-stream:{$userId}:{$slotNumber}", self::SLOT_LEASE_SECONDS);

            // Every Laravel lock store extends Lock, which supports the owner-checked refresh().
            if ($streamSlot instanceof Lock && $streamSlot->get()) {
                return $streamSlot;
            }
        }

        return null;
    }
}
