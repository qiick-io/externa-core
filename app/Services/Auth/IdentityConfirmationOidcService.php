<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Data\StepUpIdentityData;
use Qiick\Access\Enums\StepUpMethodEnum;
use Qiick\Access\StepUp\StepUpService;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Exceptions\OidcException;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\StepUpAuthenticationService;

/** Reuses the configured and already registered provider callback for step-up. */
final readonly class IdentityConfirmationOidcService
{
    private const string ATTEMPTS = 'identity_confirmation.oidc';

    public function __construct(
        private ProviderConfigurationRepositoryContract $providers,
        private StepUpAuthenticationService $stepUp,
        private OidcEmailOwnershipService $emailOwnership,
    ) {}

    /** @param array{prompt: string, max_age: int, state: string, nonce: string, code_challenge: string, code_challenge_method: string} $parameters */
    public function redirect(string $issuer, array $parameters): string
    {
        abort_unless($this->providers->configuration()->issuer === $issuer, 403);
        $url = $this->stepUp->authorizationUrl($issuer, $parameters);
        $session = request()->session();
        $attempts = $session->get(self::ATTEMPTS, []);
        $attempts[$parameters['state']] = ['nonce' => $parameters['nonce'], 'expires' => now()->unix() + StepUpService::FRESHNESS];
        $session->put(self::ATTEMPTS, array_slice($attempts, -10, preserve_keys: true));

        return $url;
    }

    public function hasPendingAttempt(Request $request): bool
    {
        $state = $request->query('state');

        return is_string($state) && preg_match('/\A[a-f0-9]{64}\z/D', $state) === 1
            && $request->session()->has(self::ATTEMPTS.'.'.$state);
    }

    /** After fresh linked-provider authentication, wait until user-row locks are released before taking the Access state lock. */
    public function resetProviderAuthenticatorAfterCommit(string $userId): void
    {
        if (config('access.step_up.enabled') !== true) {
            return;
        }

        DB::afterCommit(
            static fn () => app(StepUpService::class)->resetAuthenticator($userId, StepUpMethodEnum::IdentityProvider),
        );
    }

    public function claims(string $issuer, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): ?StepUpIdentityData
    {
        $request = request();
        if (! $this->hasPendingAttempt($request)) {
            return null;
        }

        $attempt = $request->session()->pull(self::ATTEMPTS.'.'.$request->query('state'));
        if ($attempt['expires'] <= now()->unix()) {
            return null;
        }

        $linked = UserIdentity::query()->useWritePdo()
            ->where('user_id', $request->user('web')?->getAuthIdentifier())
            ->where('issuer', $issuer)
            ->first();
        $user = $linked?->user()->useWritePdo()->first();
        if ($linked === null || ! $user instanceof User) {
            return null;
        }

        try {
            $nonce = $attempt['nonce'];
            $identity = $this->stepUp->authenticate($request, $issuer, $linked->subject, $code, $verifier, $nonce);
            if (! $this->emailOwnership->hasMatchingLink($user, $linked, $identity->claims)) {
                return null;
            }

            $authenticatedAt = $identity->authTime();

            return $authenticatedAt !== null
                ? new StepUpIdentityData($issuer, $identity->subject, $nonce, $authenticatedAt, $identity->acr(), $identity->amr() ?? [])
                : null;
        } catch (OidcException) {
            return null;
        }
    }
}
