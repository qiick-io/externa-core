<?php

declare(strict_types=1);

namespace App\Actions;

use App\Actions\Auth\DeletePasskeyAction;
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
        private DeletePasskeyAction $deletePasskey,
    ) {}

    /** The caller locks the user row and owns the transaction. */
    public function execute(
        User $user,
        bool $shouldRevokeApiCredentials = true,
        bool $shouldRevokePasskeys = true,
        ?bool $hasUsablePasswordAfterChange = null,
        bool $shouldRevokeTotp = false,
    ): void {
        if ($shouldRevokePasskeys) {
            $this->continuity->assertCanRevokePasskeyAccess(
                $user,
                $hasUsablePasswordAfterChange ?? ($user->password !== null),
                shouldKeepTotp: ! $shouldRevokeTotp,
            );
            $user->passkeys()->delete();
        } elseif ($shouldRevokeTotp) {
            $this->continuity->assertCanDisableTwoFactor($user);
        }

        if ($shouldRevokeTotp) {
            $user->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ]);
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

    /** The caller locks the user row within the automatic-link transaction. */
    public function revokePasskeysPredatingPasswordRecovery(User $user): void
    {
        $passkeys = $user->passkeys()->where('is_pending_sso_link_revocation', true)->get();

        if ($passkeys->isEmpty()) {
            return;
        }

        foreach ($passkeys as $passkey) {
            $this->deletePasskey->execute($user, $passkey);
        }

        $this->execute($user, shouldRevokeApiCredentials: false, shouldRevokePasskeys: false);
    }
}
