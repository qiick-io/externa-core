<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\BrowserSessionData;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Reads the user's signed-in browsers from the database session store.
 *
 * ponytail: works only with `SESSION_DRIVER=database` (the default); other drivers
 * cannot list sessions per user, and the page then shows only the current one.
 * The browser and platform come from a few user-agent patterns, not a full parser.
 */
final class BrowserSessionService
{
    private const int LOOKUP_BATCH_SIZE = 500;

    /**
     * @return LengthAwarePaginator<int, BrowserSessionData> most recently active first
     */
    public function sessionsFor(User $user, string $currentSessionId, int $perPage): LengthAwarePaginator
    {
        if (config('session.driver') !== 'database') {
            return new LengthAwarePaginator([], 0, $perPage);
        }

        return $this->sessions($user)
            ->orderByDesc('last_activity')
            ->orderBy('id')
            ->paginate($perPage, ['id', 'ip_address', 'user_agent', 'last_activity'])
            ->withQueryString()
            ->through(fn (stdClass $session): BrowserSessionData => new BrowserSessionData(
                publicId: $this->publicId((string) $session->id),
                ipAddress: $session->ip_address,
                browser: $this->browser((string) $session->user_agent),
                platform: $this->platform((string) $session->user_agent),
                isCurrentDevice: hash_equals($currentSessionId, (string) $session->id),
                lastActiveAt: (int) $session->last_activity,
            ));
    }

    public function hasOtherSessions(User $user, string $currentSessionId): bool
    {
        return config('session.driver') === 'database'
            && $this->sessions($user)->where('id', '!=', $currentSessionId)->exists();
    }

    /**
     * The session id behind a public id, limited to this user's sessions.
     */
    public function sessionIdFor(User $user, string $publicId): ?string
    {
        if (config('session.driver') !== 'database') {
            return null;
        }

        // The public id is a one-way hash, so scan this user's session ids in pages and stop at the match.
        foreach ($this->sessions($user)->select('id')->lazyById(self::LOOKUP_BATCH_SIZE, 'id') as $session) {
            if (hash_equals($this->publicId((string) $session->id), $publicId)) {
                return (string) $session->id;
            }
        }

        return null;
    }

    private function sessions(User $user): Builder
    {
        return DB::connection(config('session.connection'))
            ->table((string) config('session.table'))
            ->where('user_id', $user->getKey());
    }

    public function publicId(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    private function browser(string $userAgent): string
    {
        $browserPatterns = [
            'Edge' => '/Edg\//',
            'Opera' => '/OPR\//',
            'Firefox' => '/Firefox\//',
            'Chrome' => '/Chrome\//',
            'Safari' => '/Safari\//',
        ];

        foreach ($browserPatterns as $browserName => $pattern) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $browserName;
            }
        }

        return 'Unknown';
    }

    private function platform(string $userAgent): string
    {
        $platformPatterns = [
            'iOS' => '/iPhone|iPad|iPod/',
            'Android' => '/Android/',
            'macOS' => '/Macintosh|Mac OS X/',
            'Windows' => '/Windows/',
            'Linux' => '/Linux/',
        ];

        foreach ($platformPatterns as $platformName => $pattern) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $platformName;
            }
        }

        return 'Unknown';
    }
}
