<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Ai\Support\SafeRemoteUrlValidator;
use App\Auth\Oidc\GenericOidcProvider;
use App\Services\Settings\Project\ProjectSecuritySettingsService;
use Closure;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Two\AbstractProvider;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * Builds a Socialite OIDC driver from project settings + issuer discovery.
 */
class OidcSocialiteFactoryService
{
    public function __construct(
        private readonly ProjectSecuritySettingsService $securitySettings,
    ) {}

    public function isEnabled(): bool
    {
        return $this->securitySettings->isOidcEnabled()
            && $this->securitySettings->oidcIssuer() !== null
            && $this->securitySettings->oidcClientId() !== null
            && $this->securitySettings->oidcClientSecret() !== null;
    }

    public function driver(): AbstractProvider
    {
        if (! $this->isEnabled()) {
            throw new RuntimeException('OIDC is not configured.');
        }

        $issuer = rtrim((string) $this->securitySettings->oidcIssuer(), '/');
        $discovery = $this->discover($issuer);
        $discovery = $this->rewriteServerEndpoints($discovery);

        $authUrl = is_string($discovery['authorization_endpoint'] ?? null)
            ? $discovery['authorization_endpoint']
            : '';
        $tokenUrl = is_string($discovery['token_endpoint'] ?? null)
            ? $discovery['token_endpoint']
            : '';
        $userInfoUrl = is_string($discovery['userinfo_endpoint'] ?? null)
            ? $discovery['userinfo_endpoint']
            : '';

        if ($authUrl === '' || $tokenUrl === '' || $userInfoUrl === '') {
            throw new RuntimeException('OIDC discovery missing required endpoints.');
        }

        $handler = HandlerStack::create();
        $handler->push($this->pinRequests(...));

        return new GenericOidcProvider(
            request(),
            (string) $this->securitySettings->oidcClientId(),
            (string) $this->securitySettings->oidcClientSecret(),
            route('auth.oidc.callback'),
            ['handler' => $handler],
            $authUrl,
            $tokenUrl,
            $userInfoUrl,
        );
    }

    /**
     * Guzzle middleware for the token and userinfo requests. Discovery is cached for hours, so
     * each request, also after a redirect, checks its address again and connects to that one.
     *
     * @param  callable(RequestInterface, array<string, mixed>): PromiseInterface  $handler
     * @return Closure(RequestInterface, array<string, mixed>): PromiseInterface
     */
    public function pinRequests(callable $handler): Closure
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $serverOrigin = $this->dockerServerOrigin();

            // The operator sets this origin in the environment; it is a container name by design.
            if ($serverOrigin !== null && ! UriComparator::isCrossOrigin(new Uri($serverOrigin), $request->getUri())) {
                return $handler($request, $options);
            }

            $inspected = SafeRemoteUrlValidator::inspectOidcEndpoint((string) $request->getUri());

            if ($inspected['error'] !== null) {
                throw new RuntimeException('OIDC endpoint is not allowed.');
            }

            $options['curl'] = SafeRemoteUrlValidator::pinnedCurlOptions($inspected);

            return $handler($request, $options);
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function discover(string $issuer): array
    {
        $fetchBase = $this->dockerDiscoveryBase() ?? $issuer;

        $cacheKey = 'oidc.discovery.'.sha1($issuer.'|'.$fetchBase);

        /** @var array<string, mixed> $cached */
        $cached = Cache::remember($cacheKey, now()->addHours(6), function () use ($fetchBase): array {
            $discoveryUrl = $fetchBase.'/.well-known/openid-configuration';
            $inspected = SafeRemoteUrlValidator::inspectOidcEndpoint($discoveryUrl);
            if ($inspected['error'] !== null) {
                throw new RuntimeException('OIDC discovery URL is not allowed.');
            }

            $response = Http::timeout(10)
                ->acceptJson()
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => SafeRemoteUrlValidator::pinnedCurlOptions($inspected),
                ])
                ->get($discoveryUrl);

            if (! $response->successful()) {
                throw new RuntimeException('OIDC discovery request failed.');
            }

            $json = $response->json();

            if (! is_array($json)) {
                return [];
            }

            foreach (['token_endpoint', 'userinfo_endpoint', 'authorization_endpoint'] as $key) {
                $endpoint = $json[$key] ?? null;
                if (! is_string($endpoint) || $endpoint === '') {
                    continue;
                }
                if (SafeRemoteUrlValidator::validateOidcEndpoint($endpoint) !== null) {
                    throw new RuntimeException('OIDC discovery returned a disallowed endpoint.');
                }
            }

            return $json;
        });

        return $cached;
    }

    /**
     * Rewrite token/userinfo hosts for Docker (browser issuer ≠ container DNS).
     *
     * @param  array<string, mixed>  $discovery
     * @return array<string, mixed>
     */
    private function rewriteServerEndpoints(array $discovery): array
    {
        $origin = $this->dockerServerOrigin();
        if ($origin === null) {
            return $discovery;
        }

        foreach (['token_endpoint', 'userinfo_endpoint'] as $key) {
            $url = $discovery[$key] ?? null;
            if (! is_string($url) || $url === '') {
                continue;
            }

            $discovery[$key] = (string) preg_replace('#^https?://[^/]+#', $origin, $url);
        }

        return $discovery;
    }

    /**
     * Optional Compose override; ignored under APP_ENV=testing so Pest Http::fake works.
     */
    private function dockerDiscoveryBase(): ?string
    {
        if (app()->environment('testing')) {
            return null;
        }

        $base = config('services.oidc.discovery_base');

        return is_string($base) && trim($base) !== '' ? rtrim(trim($base), '/') : null;
    }

    private function dockerServerOrigin(): ?string
    {
        if (app()->environment('testing')) {
            return null;
        }

        $origin = config('services.oidc.server_origin');

        return is_string($origin) && trim($origin) !== '' ? rtrim(trim($origin), '/') : null;
    }
}
