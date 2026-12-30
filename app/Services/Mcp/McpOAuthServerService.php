<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use DateInterval;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Passport;

/**
 * Whether Externa is the authorization server of its own MCP endpoint (#802 / #815), and the
 * resource identifier tokens are issued for.
 *
 * Discovery documents and dynamic registration come from {@see Registrar::oauthRoutes()} /
 * laravel/mcp (`mcp:use` on the wire). Consent maps that wire scope to a narrowed grant
 * (role, API-key scopes, collections) stored as an `api_keys` row; this service does not
 * republish scope vocabularies.
 *
 * - The issuer is the app URL and the resource is `{APP_URL}/mcp`, both without a trailing slash
 *   (RFC 8414 §2, RFC 8707 §2).
 * - Clients register themselves as public clients and prove possession with PKCE (S256 only).
 *   Only the authorization code and refresh token grants are accepted at the token endpoint.
 * - Missing or unusable Passport keys fail closed: OAuth can be configured on, but endpoints
 *   refuse with a clear error until keys exist and are loadable (never a 500 from league).
 */
final class McpOAuthServerService
{
    public const string ISSUER_REQUIREMENT = 'APP_URL must use HTTPS. HTTP is allowed only on localhost, 127.0.0.1 or [::1].';

    /** The MCP endpoint path, relative to the app URL. */
    public const string MCP_PATH = 'mcp';

    /** Wire scope advertised by laravel/mcp and stored on Passport tokens. */
    public const string WIRE_SCOPE = Registrar::OAUTH_SCOPE;

    /** @var list<string> */
    public const array SUPPORTED_GRANT_TYPES = ['authorization_code', 'refresh_token'];

    /** @var list<string> */
    public const array SUPPORTED_CODE_CHALLENGE_METHODS = ['S256'];

    public function __construct(private readonly McpOAuthSettingsService $settings) {}

    /**
     * Whether OAuth for remote MCP clients is configured on. It needs the MCP endpoint itself:
     * OAuth on with MCP off serves nothing. Keys are checked separately ({@see hasPassportKeys()}).
     */
    public function isEnabled(): bool
    {
        return $this->hasValidIssuer() && $this->isConfiguredEnabled();
    }

    public function isConfiguredEnabled(): bool
    {
        return (bool) config('ai.mcp.enabled', true)
            && (bool) config('ai.mcp.oauth.enabled', true)
            && $this->settings->isEnabled();
    }

    /**
     * Whether Passport can sign and verify tokens. Env PEM wins over files in `storage/`.
     * A half-set env pair (only one of private/public) is treated as missing; key files must
     * exist, be readable, and have modes league accepts (400/440/600/640/660) so a world-readable
     * 644 never becomes a 500 when CryptKey emits a notice.
     */
    public function hasPassportKeys(): bool
    {
        $privateKey = config('passport.private_key');
        $publicKey = config('passport.public_key');
        $hasPrivateEnv = is_string($privateKey) && $privateKey !== '';
        $hasPublicEnv = is_string($publicKey) && $publicKey !== '';

        if ($hasPrivateEnv || $hasPublicEnv) {
            return $hasPrivateEnv && $hasPublicEnv;
        }

        $privatePath = Passport::keyPath('oauth-private.key');
        $publicPath = Passport::keyPath('oauth-public.key');

        return $this->keyFileIsUsable($privatePath) && $this->keyFileIsUsable($publicPath);
    }

    /**
     * Configured on and able to serve: missing keys keep routes from minting tokens.
     */
    public function isReady(): bool
    {
        return $this->isEnabled() && $this->hasPassportKeys();
    }

    /**
     * RFC 8414 issuer identifier: `config('app.url')`, never the request Host header.
     */
    public function issuer(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /**
     * Discovery and authorization callbacks must identify the same issuer (RFC 9207 §2.3).
     */
    public function discoveryIssuer(): string
    {
        return (string) (config('mcp.authorization_server') ?? $this->issuer());
    }

    /** Allow plaintext only for the explicit loopback development hosts. */
    public function hasValidIssuer(): bool
    {
        $issuer = parse_url($this->issuer());

        if ($issuer === false) {
            return false;
        }

        $scheme = strtolower($issuer['scheme'] ?? '');
        $host = strtolower($issuer['host'] ?? '');

        return $host !== ''
            && ($scheme === 'https' || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)));
    }

    /**
     * RFC 8707 resource identifier of the MCP endpoint: the audience every access token is issued
     * for and checked against on every call.
     *
     * @return non-empty-string
     */
    public function resourceIdentifier(): string
    {
        return $this->issuer().'/'.self::MCP_PATH;
    }

    /**
     * Whether an RFC 8707 `resource` parameter names the MCP endpoint. Absent or non-string
     * values are refused (`invalid_target`): clients must send the audience explicitly.
     */
    public function acceptsResource(mixed $resource): bool
    {
        return is_string($resource) && rtrim($resource, '/') === $this->resourceIdentifier();
    }

    /**
     * Where the RFC 9728 metadata of the MCP endpoint lives: the well-known prefix inserted before
     * the resource path, as clients derive it from the resource identifier.
     */
    public function protectedResourceMetadataUrl(): string
    {
        return $this->issuer().'/.well-known/oauth-protected-resource/'.self::MCP_PATH;
    }

    /**
     * What Passport accepts as an OAuth scope string: only laravel/mcp's `mcp:use`. The consent
     * screen maps that to API-key scopes on the grant row.
     *
     * @return array<string, string>
     */
    public function scopeDescriptions(): array
    {
        return [
            self::WIRE_SCOPE => 'Use the MCP server with the access the user grants',
        ];
    }

    /**
     * The access token lifetime. Short on purpose: revocation also takes effect at once, but a
     * leaked token should not outlive a working day.
     */
    public function accessTokenLifetime(): DateInterval
    {
        return new DateInterval(sprintf('PT%dM', max(1, (int) config('ai.mcp.oauth.access_token_ttl_minutes', 60))));
    }

    public function refreshTokenLifetime(): DateInterval
    {
        return new DateInterval(sprintf('P%dD', max(1, (int) config('ai.mcp.oauth.refresh_token_ttl_days', 30))));
    }

    /**
     * Hours after registration a client with no successful authorisation is pruned.
     */
    public function unusedClientRetentionHours(): int
    {
        return max(1, (int) config('ai.mcp.oauth.unused_client_retention_hours', 24));
    }

    /**
     * Soft global cap on registered (not revoked) OAuth clients.
     */
    public function registrationGlobalCap(): int
    {
        return max(1, (int) config('ai.mcp.oauth.registrations_global_cap', 10_000));
    }

    /**
     * Whether a Passport key file is readable and has a mode CryptKey accepts (no E_USER_NOTICE).
     */
    private function keyFileIsUsable(string $path): bool
    {
        if (! is_readable($path)) {
            return false;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return true;
        }

        $permissions = decoct(fileperms($path) & 0777);

        return in_array($permissions, ['400', '440', '600', '640', '660'], true);
    }
}
