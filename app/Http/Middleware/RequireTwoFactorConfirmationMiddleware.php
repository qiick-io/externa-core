<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Managing a confirmed authenticator needs a fresh proof of a second factor, because a stolen
 * session with a saved password could otherwise turn it off or copy it. Enrollment stays open.
 */
final class RequireTwoFactorConfirmationMiddleware
{
    public const int MAX_AGE_SECONDS = RequireSensitiveConfirmationMiddleware::MAX_AGE_SECONDS;

    public const string SESSION_KEY = 'auth.factor_confirmed_at';

    /** @var list<string> */
    public const array ROUTES = [
        'two-factor.disable',
        'two-factor.qr-code',
        'two-factor.secret-key',
        'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes',
    ];

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || $user->two_factor_confirmed_at === null) {
            return $next($request);
        }

        $now = now()->getTimestamp();
        $confirmedAt = (int) $request->session()->get(self::SESSION_KEY, 0);
        if ($confirmedAt > 0 && $confirmedAt <= $now && $now - $confirmedAt <= self::MAX_AGE_SECONDS) {
            return $next($request);
        }

        $request->session()->put('url.intended', route('security.edit'));
        $url = route('two-factor-confirmation.show');

        return $request->expectsJson()
            ? response()->json(['message' => __('Confirm with your authenticator app or a passkey.'), 'redirect' => $url], 423)
            : redirect($url, 303);
    }
}
