<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Qiick\Access\Data\StepUpIdentityData;
use Qiick\Access\StepUp\StepUpService;
use Qiick\Oidc\Contracts\ProviderConfigurationRepositoryContract;
use Qiick\Oidc\Enums\TokenEndpointAuthMethodEnum;
use Qiick\Oidc\Exceptions\OidcException;
use Qiick\Oidc\Models\UserIdentity;
use Qiick\Oidc\Services\DiscoveryService;
use Qiick\Oidc\Services\IdentityProviderHttpService;
use Qiick\Oidc\Services\IdTokenValidatorService;
use Qiick\Oidc\Services\UserinfoService;

/** Reuses the configured and already registered provider callback for step-up. */
final readonly class IdentityConfirmationOidcService
{
    private const string ATTEMPTS = 'identity_confirmation.oidc';

    public function __construct(
        private ProviderConfigurationRepositoryContract $providers,
        private DiscoveryService $discovery,
        private IdentityProviderHttpService $http,
        private IdTokenValidatorService $tokens,
        private OidcEmailOwnershipService $emailOwnership,
        private UserinfoService $userinfo,
    ) {}

    /** @param array{prompt: string, max_age: int, state: string, nonce: string, code_challenge: string, code_challenge_method: string} $parameters */
    public function redirect(string $issuer, array $parameters): string
    {
        $provider = $this->providers->configuration();
        abort_unless($provider->issuer === $issuer, 403);
        $metadata = $this->discovery->discover($provider);
        $session = request()->session();
        $attempts = $session->get(self::ATTEMPTS, []);
        $attempts[$parameters['state']] = ['nonce' => $parameters['nonce'], 'expires' => now()->unix() + StepUpService::FRESHNESS];
        $session->put(self::ATTEMPTS, array_slice($attempts, -10, preserve_keys: true));

        return $metadata->authorizationEndpoint.(str_contains($metadata->authorizationEndpoint, '?') ? '&' : '?').http_build_query([
            ...$parameters,
            'client_id' => $provider->clientId,
            'redirect_uri' => $provider->redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', $provider->scopes),
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    public function hasPendingAttempt(Request $request): bool
    {
        $state = $request->query('state');

        return is_string($state) && preg_match('/\A[a-f0-9]{64}\z/D', $state) === 1
            && $request->session()->has(self::ATTEMPTS.'.'.$state);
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

        try {
            $provider = $this->providers->configuration();
            if ($provider->issuer !== $issuer) {
                return null;
            }

            $metadata = $this->discovery->discover($provider);
            $responseIssuer = $request->query('iss');
            if (($responseIssuer !== null || $metadata->isAuthorizationResponseIssuerSupported) && $responseIssuer !== $issuer) {
                return null;
            }

            $headers = [];
            $formAuthentication = [];
            if ($provider->isPublicClient()) {
                $formAuthentication = ['client_id' => $provider->clientId];
            } elseif ($provider->tokenEndpointAuthMethod === TokenEndpointAuthMethodEnum::ClientSecretPost) {
                $formAuthentication = ['client_id' => $provider->clientId, 'client_secret' => (string) $provider->clientSecret];
            } else {
                $credentials = urlencode($provider->clientId).':'.urlencode((string) $provider->clientSecret);
                $headers = ['Authorization' => 'Basic '.base64_encode($credentials)];
            }

            $response = $this->http->postForm($metadata->tokenEndpoint, [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'code_verifier' => $verifier,
                'redirect_uri' => $provider->redirectUri,
                ...$formAuthentication,
            ], $headers);
            $tokenType = $response['token_type'] ?? null;
            if (! is_string($response['id_token'] ?? null) || ! is_string($response['access_token'] ?? null)
                || ! is_string($tokenType) || strcasecmp($tokenType, 'Bearer') !== 0) {
                return null;
            }

            $nonce = $attempt['nonce'];
            $claims = $this->tokens->validate($response['id_token'], $metadata, $provider, $nonce, $response['access_token']);
            $linked = UserIdentity::query()->useWritePdo()
                ->where('issuer', $issuer)
                ->where('subject', $claims['sub'])
                ->first();
            $user = $linked?->user()->useWritePdo()->first();
            if ($linked === null || ! $user instanceof User) {
                return null;
            }

            $hasMatchingLink = $this->emailOwnership->hasMatchingLink($user, $linked, $claims);
            if (! $hasMatchingLink && ! is_string($claims['email'] ?? null) && config()->boolean('oidc.userinfo', true)) {
                $userinfo = $this->userinfo->fetch($metadata, $response['access_token'], $claims['sub']);
                $hasMatchingLink = $this->emailOwnership->hasMatchingLink($user, $linked, $userinfo);
            }

            if (! $hasMatchingLink) {
                return null;
            }

            $authenticatedAt = $claims['auth_time'] ?? null;
            $acr = $claims['acr'] ?? null;
            $amr = $claims['amr'] ?? [];

            return is_int($authenticatedAt)
                ? new StepUpIdentityData($issuer, $claims['sub'], $nonce, $authenticatedAt, is_string($acr) ? $acr : null, is_array($amr) ? array_values(array_filter($amr, is_string(...))) : [])
                : null;
        } catch (OidcException) {
            return null;
        }
    }
}
