<?php

declare(strict_types=1);

namespace App\Actions;

use App\Http\Middleware\EnsureActiveBrowserUserMiddleware;
use App\Models\User;
use App\Services\Api\ApiKeyOwnerLifecycleService;
use App\Services\Auth\OidcBreakGlassContinuityService;
use App\Services\Mcp\McpClientCredentialsService;
use Illuminate\Support\Str;
use Laravel\Passport\Token;

/** Discard credentials that could have been enrolled before mailbox ownership was proven. */
final readonly class RevokeUnprovenUserCredentialsAction
{
    public function __construct(
        private ApiKeyOwnerLifecycleService $credentials,
        private OidcBreakGlassContinuityService $continuity,
    ) {}

    /** The caller locks the user row and owns the transaction. */
    public function execute(
        User $user,
        bool $shouldRevokeApiCredentials = true,
        bool $shouldRevokePasskeys = true,
        ?bool $hasUsablePasswordAfterChange = null,
    ): void {
        if ($shouldRevokePasskeys) {
            $this->continuity->assertCanRevokePasskeyAccess($user, $hasUsablePasswordAfterChange ?? ($user->password !== null));
            $user->passkeys()->delete();
        }

        $sessionVersion = Str::uuid()->toString();
        $user->forceFill([
            'remember_token' => Str::random(60),
            'browser_session_version' => $sessionVersion,
        ])->save();

        if ($shouldRevokeApiCredentials) {
            $this->credentials->revokeForOwner($user, 'recovered email ownership', shouldDeactivatePrincipal: false);
            McpClientCredentialsService::revokeTokens(fn () => Token::query()->where('user_id', $user->id));
        }

        $request = request();
        $currentSessionId = null;

        if ($request->hasSession() && $request->routeIs('verification.verify')) {
            $request->session()->put(EnsureActiveBrowserUserMiddleware::SESSION_VERSION_KEY, $sessionVersion);
            $currentSessionId = $request->session()->getId();
        }

        if (config('session.driver') === 'database') {
            app(DeleteBrowserSessionsAction::class)->execute($user, $currentSessionId);
        }
    }
}
