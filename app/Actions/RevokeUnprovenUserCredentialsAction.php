<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Services\Api\ApiKeyOwnerLifecycleService;
use App\Services\Mcp\McpClientCredentialsService;
use Illuminate\Support\Str;
use Laravel\Passport\Token;

/** Discard credentials that could have been enrolled before mailbox ownership was proven. */
final readonly class RevokeUnprovenUserCredentialsAction
{
    public function __construct(private ApiKeyOwnerLifecycleService $credentials) {}

    /** The caller locks the user row and owns the transaction. */
    public function execute(User $user): void
    {
        $user->passkeys()->delete();
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'remember_token' => Str::random(60),
        ])->save();

        $this->credentials->revokeForOwner($user, 'recovered email ownership', shouldDeactivatePrincipal: false);
        McpClientCredentialsService::revokeTokens(fn () => Token::query()->where('user_id', $user->id));

        if (config('session.driver') === 'database') {
            $request = request();
            $currentSessionId = $request->hasSession() && $request->routeIs('verification.verify')
                ? $request->session()->getId()
                : null;
            app(DeleteBrowserSessionsAction::class)->execute($user, $currentSessionId);
        }
    }
}
