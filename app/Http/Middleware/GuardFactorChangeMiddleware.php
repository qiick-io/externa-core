<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\SensitiveIdentityActionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after the identity confirmation on the factor routes: refuses replacing a confirmed
 * authenticator in place, keeps a passkey holder's new authenticator to the session that started it,
 * and spends one strong confirmation on the one passkey ceremony it started.
 */
final readonly class GuardFactorChangeMiddleware
{
    /** @var list<string> */
    public const array ROUTES = [
        'two-factor.enable', 'two-factor.confirm', 'two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes',
        'two-factor.disable', 'two-factor.regenerate-recovery-codes', 'passkey.registration-options', 'passkey.store',
    ];

    public function __construct(private SensitiveIdentityActionService $actions) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 403);

        // Fortify would swap the seed and recovery codes, or repeat the confirmation of the current ones.
        abort_if($request->routeIs('two-factor.enable', 'two-factor.confirm') && $user->two_factor_confirmed_at !== null, 403);

        $hasPasskey = $user->passkeys()->exists();
        // Fortify shows a pending secret to any password-confirmed browser. A passkey holder's stays with the
        // session whose strong confirmation started it.
        $isPending = $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null;
        abort_if($isPending && $hasPasskey && $request->routeIs(
            'two-factor.confirm', 'two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes',
            'two-factor.disable', 'two-factor.regenerate-recovery-codes',
        )
            && ! $this->actions->isPendingAuthenticatorOf($request, $user), 403);

        if ($request->routeIs('passkey.store') && $this->actions->passkeyReceipt($request, $user) !== null
            && ! $this->actions->spendPasskeyReceipt($request, $user)) {
            abort(403);
        }

        $response = $next($request);

        if ($response->isSuccessful() || $response->isRedirection()) {
            $hasFactor = $hasPasskey || $user->two_factor_confirmed_at !== null;
            if ($hasFactor && $request->routeIs('passkey.registration-options')) {
                $this->actions->issuePasskeyReceipt($request, $user);
            }
            if ($hasPasskey && $request->routeIs('two-factor.enable')) {
                $this->actions->rememberPendingAuthenticator($request, $user->refresh());
            }
        }

        return $response;
    }
}
