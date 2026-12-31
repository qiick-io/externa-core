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
use RuntimeException;

/** Discard credentials that could have been enrolled before mailbox ownership was proven. */
final readonly class RevokeUnprovenUserCredentialsAction
{
    public function __construct(
        private ApiKeyOwnerLifecycleService $credentials,
        private OidcBreakGlassContinuityService $continuity,
    ) {}

    /**
     * The caller locks the user row and owns the transaction.
     *
     * @return int Number of active legacy keys deferred until their ownership review
     */
    public function execute(
        User $user,
        bool $shouldRevokeApiCredentials = true,
        bool $shouldRevokePasskeys = true,
        ?bool $hasUsablePasswordAfterChange = null,
        bool $shouldRevokeTotp = false,
        ?string $recoveryReason = null,
        ?User $recoveryActor = null,
    ): int {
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
        $didSave = $user->forceFill([
            'remember_token' => Str::random(60),
            'browser_session_version' => $sessionVersion,
        ])->save();

        if (! $didSave) {
            throw new RuntimeException('Unable to revoke browser sessions.');
        }

        $skippedLegacyKeys = 0;
        if ($shouldRevokeApiCredentials) {
            $skippedLegacyKeys = $this->credentials->revokeForOwner(
                $user,
                $recoveryReason ?? 'recovered email ownership',
                shouldDeactivatePrincipal: false,
                shouldRequireAudit: $recoveryReason !== null,
                recoveryActor: $recoveryActor,
            );
            McpClientCredentialsService::revokeTokens(fn () => Token::query()->where('user_id', $user->id));
        }

        $request = request();
        $currentSessionId = null;

        if ($request->hasSession() && $request->routeIs('verification.verify', 'profile.update', 'users.update')
            && $user->is($request->user('web'))) {
            $request->session()->put(EnsureActiveBrowserUserMiddleware::SESSION_VERSION_KEY, $sessionVersion);
            $currentSessionId = $request->session()->getId();
        }

        if (config('session.driver') === 'database') {
            app(DeleteBrowserSessionsAction::class)->execute($user, $currentSessionId);
        }

        return $skippedLegacyKeys;
    }
}
