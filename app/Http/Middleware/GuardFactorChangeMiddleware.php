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
 * authenticator in place and keeps one strong confirmation to the passkey ceremony it started.
 */
final readonly class GuardFactorChangeMiddleware
{
    /** @var list<string> */
    public const array ROUTES = ['two-factor.enable', 'two-factor.confirm', 'passkey.registration-options', 'passkey.store'];

    public function __construct(private SensitiveIdentityActionService $actions) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');
        abort_unless($user instanceof User, 403);

        // Fortify would swap the seed and recovery codes, or repeat the confirmation of the current ones.
        abort_if($request->routeIs('two-factor.enable', 'two-factor.confirm') && $user->two_factor_confirmed_at !== null, 403);

        $hasFactor = $user->two_factor_confirmed_at !== null || $user->passkeys()->exists();
        if ($hasFactor && $request->routeIs('passkey.registration-options') && ! $this->actions->hasPasskeyEnrollment($request, $user)) {
            $this->actions->beginPasskeyEnrollment($request, $user);
        }
        if ($request->routeIs('passkey.store')) {
            $request->session()->forget(SensitiveIdentityActionService::PASSKEY_ENROLLMENT);
        }

        return $next($request);
    }
}
