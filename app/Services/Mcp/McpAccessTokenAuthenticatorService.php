<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Exceptions\ApiKeyRejectedException;
use App\Models\ApiKey;
use App\Services\Api\ApiKeyAuthenticatorService;
use Illuminate\Http\Request;
use JsonException;
use Laravel\Passport\Client;
use Laravel\Passport\Token;
use Lcobucci\JWT\Encoding\CannotDecodeContent;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;

/**
 * The OAuth door of the MCP endpoint (#802): turns a presented access token into the grant row
 * it was issued under, then hands that row to the same checks an API key goes through.
 *
 * In order, each failure answering `401 invalid_token` (RFC 6750) unless noted:
 *
 * 1. Passport's resource server verifies the signature, the expiry and that the token row is not
 *    revoked (a purged row counts as revoked). Around it, the RFC 9068 profile
 *    ({@see McpOAuthAccessTokenService}): `typ` `at+jwt`, `iss` this issuer, `aud` naming this
 *    endpoint, `exp` and `iat` as numbers, `sub`, `client_id` and `scope` as strings. A token
 *    issued before that profile is refused here; the client refreshes it.
 * 2. The token names this endpoint as its audience (RFC 8707): a token recorded for another
 *    resource, or for none, is refused even though this server issued it.
 * 3. Its client still exists and is not revoked.
 * 4. It is bound to a grant row for the same client and the same user.
 * 5. Its wire scopes are exactly `mcp:use` (laravel/mcp). The grant row holds the narrowed
 *    API-key scopes; replacing a grant revokes earlier tokens, so a stale code cannot keep
 *    wider access.
 * 6. {@see ApiKeyAuthenticatorService::authorizeCredential()} on the grant row: revocation,
 *    owner, role, usable resource scopes (`403 insufficient_scope`), usage. The very code an API key
 *    passes through, so the two doors cannot disagree.
 *
 * Nothing is cached: revoking a grant or a token is effective on the next call.
 */
final class McpAccessTokenAuthenticatorService
{
    public function __construct(
        private readonly ApiKeyAuthenticatorService $apiKeyAuthenticator,
        private readonly McpOAuthServerService $oauthServer,
        private readonly McpOAuthRedirectUriService $redirectUriService,
    ) {}

    /**
     * The grant row the access token acts under, checked for this request.
     *
     * @throws ApiKeyRejectedException
     */
    public function authenticate(Request $request): ApiKey
    {
        $presented = $this->presentedToken($request);
        $verifiedRequest = $this->verifySignedToken($request);
        $claims = $presented['claims'];

        // Checked as a non-empty string before League ran.
        $tokenId = (string) $verifiedRequest->getAttribute('oauth_access_token_id');

        // League verified the same JWT the profile was read from (same jti). Nothing below reads
        // a claim the profile has not typed: League's own attributes keep whatever JSON held.
        if ($tokenId !== ($claims['jti'] ?? null) || ! $this->hasAccessTokenProfile($presented['type'], $claims, $presented['audience'])) {
            throw ApiKeyRejectedException::invalidAccessToken(__('The access token is not valid.'));
        }

        $userId = $claims['sub'] ?? null;

        if (! is_string($userId)) {
            throw ApiKeyRejectedException::invalidAccessToken(__('The access token is not valid.'));
        }

        $token = Token::query()->find($tokenId);

        if (! $token instanceof Token) {
            throw ApiKeyRejectedException::revokedKey(isAccessToken: true);
        }

        // League names the client after aud[0], which is now the resource: the row names it.
        $clientId = (string) $token->getAttribute('client_id');

        if (($claims['client_id'] ?? null) !== $clientId) {
            throw ApiKeyRejectedException::invalidAccessToken(__('The access token is not valid.'));
        }

        if ($token->getAttribute('audience') !== $this->oauthServer->resourceIdentifier()) {
            throw ApiKeyRejectedException::invalidAccessToken(__('The access token was issued for another resource.'));
        }

        // Not ClientRepository::findActive(), which memoizes the client for the life of the
        // repository: a client revoked a moment ago must be refused on the very next call.
        $client = Client::query()->whereKey($clientId)->where('revoked', false)->first();

        if (! $client instanceof Client) {
            throw ApiKeyRejectedException::invalidAccessToken(__('The client this access token was issued to has been revoked.'));
        }

        if ($this->redirectUriService->clientHasBlockedRedirectHost($client)) {
            throw ApiKeyRejectedException::invalidAccessToken(__('The client redirect host is blocked on this server.'));
        }

        $grant = $this->grantFor($token, $clientId, $userId);

        if (! $this->hasWireScope($claims, $token)) {
            throw ApiKeyRejectedException::invalidAccessToken(__('The access token no longer matches what was authorized. Authorize the client again.'));
        }

        $this->apiKeyAuthenticator->authorizeCredential(
            $request,
            $grant,
            isMcpRequest: true,
        );

        return $grant;
    }

    /**
     * Signature, expiry and revocation, by Passport's resource server (league/oauth2-server).
     *
     * @throws ApiKeyRejectedException
     */
    private function verifySignedToken(Request $request): ServerRequestInterface
    {
        try {
            return app(ResourceServer::class)->validateAuthenticatedRequest(
                (new PsrHttpFactory)->createRequest($request),
            );
        } catch (OAuthServerException $exception) {
            if ($exception->getHint() === 'Access token has been revoked') {
                throw ApiKeyRejectedException::revokedKey(isAccessToken: true);
            }

            if ($this->isExpiry($exception)) {
                throw ApiKeyRejectedException::expiredKey(isAccessToken: true);
            }

            throw ApiKeyRejectedException::invalidAccessToken(__('The access token is not valid.'));
        }
    }

    /**
     * The presented JWT's `typ` and claims as JSON typed them, extracted exactly as League does.
     * Refuses here, before League reads them, a `jti` that is not a string (League passes it to a
     * string parameter) and an `aud` that is not a string or a list of strings (League reads
     * `aud[0]`): a 401, never a 500.
     *
     * @return array{type: mixed, claims: array<string, mixed>, audience: non-empty-list<non-empty-string>}
     *
     * @throws ApiKeyRejectedException
     */
    private function presentedToken(Request $request): array
    {
        $jwt = trim((string) preg_replace('/^\s*Bearer\s/i', '', (string) $request->headers->get('Authorization', '')));
        $parts = explode('.', $jwt);
        $header = count($parts) === 3 ? self::decodeSegment($parts[0]) : null;
        $claims = count($parts) === 3 ? self::decodeSegment($parts[1]) : null;

        if ($header === null || $claims === null) {
            throw ApiKeyRejectedException::invalidAccessToken(__('The access token is not valid.'));
        }

        $claims = get_object_vars($claims);
        $audience = self::audienceOf($claims['aud'] ?? null);

        if ($audience === null || ! self::isNonEmptyString($claims['jti'] ?? null)) {
            throw ApiKeyRejectedException::invalidAccessToken(__('The access token is not valid.'));
        }

        return ['type' => get_object_vars($header)['typ'] ?? null, 'claims' => $claims, 'audience' => $audience];
    }

    /**
     * A string or a non-empty JSON array of non-empty strings (RFC 7519 §4.1.3), as a list; null
     * for anything else, a JSON object included.
     *
     * @return non-empty-list<non-empty-string>|null
     */
    private static function audienceOf(mixed $audience): ?array
    {
        $audience = is_string($audience) ? [$audience] : $audience;

        if (! is_array($audience) || ! array_is_list($audience)) {
            return null;
        }

        $values = [];

        foreach ($audience as $value) {
            if (! is_string($value) || $value === '') {
                return null;
            }

            $values[] = $value;
        }

        return $values === [] ? null : $values;
    }

    /**
     * RFC 9068 §2.1, §2.2 and §4: `typ` compares as a media type, case-insensitively and with an
     * optional `application/` prefix (RFC 7515 §4.1.9); `iss` exactly the issuer; this endpoint
     * among the audiences (RFC 8707); `exp` and `iat` JSON numbers (League enforces `exp` only
     * when present, so `nbf` too when present); `sub`, `client_id` and `scope` non-empty strings;
     * League's `scopes` member a list of strings.
     *
     * @param  array<string, mixed>  $claims
     * @param  non-empty-list<non-empty-string>  $audience
     */
    private function hasAccessTokenProfile(mixed $type, array $claims, array $audience): bool
    {
        return is_string($type) && in_array(strtolower($type), [McpOAuthAccessTokenService::TYPE, 'application/'.McpOAuthAccessTokenService::TYPE], true)
            && ($claims['iss'] ?? null) === $this->oauthServer->issuer()
            && in_array($this->oauthServer->resourceIdentifier(), $audience, true)
            && self::isNumericDate($claims['exp'] ?? null)
            && self::isNumericDate($claims['iat'] ?? null)
            && (! array_key_exists('nbf', $claims) || self::isNumericDate($claims['nbf']))
            && self::scopeSetOf($claims['scopes'] ?? null) !== null
            && self::isNonEmptyString($claims['sub'] ?? null)
            && self::isNonEmptyString($claims['client_id'] ?? null)
            && self::isNonEmptyString($claims['scope'] ?? null);
    }

    /** A JOSE header or payload segment as a JSON object; null for anything else. */
    private static function decodeSegment(string $segment): ?stdClass
    {
        try {
            $decoded = json_decode((new JoseEncoder)->base64UrlDecode($segment), flags: JSON_THROW_ON_ERROR);
        } catch (CannotDecodeContent|JsonException) {
            return null;
        }

        return $decoded instanceof stdClass ? $decoded : null;
    }

    /** A JSON number (RFC 7519 §2 NumericDate), never a numeric string. */
    private static function isNumericDate(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    private static function isNonEmptyString(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    private function isExpiry(OAuthServerException $exception): bool
    {
        $violations = $exception->getPrevious();

        if (! $violations instanceof RequiredConstraintsViolated) {
            return false;
        }

        foreach ($violations->violations() as $violation) {
            if ($violation->constraint === LooseValidAt::class) {
                return true;
            }
        }

        return false;
    }

    /**
     * The grant row the token was bound to when it was issued, for the same client and user.
     *
     * @throws ApiKeyRejectedException
     */
    private function grantFor(Token $token, string $clientId, string $userId): ApiKey
    {
        $grantId = $token->getAttribute('api_key_id');
        $grant = $grantId !== null
            ? ApiKey::query()->with(['role', 'owner'])->find($grantId)
            : null;

        if (
            ! $grant instanceof ApiKey
            || $grant->oauth_client_id !== $clientId
            || (string) $grant->owner_id !== $userId
            || (string) $token->getAttribute('client_id') !== $clientId
        ) {
            throw ApiKeyRejectedException::invalidAccessToken(__('The access token is not bound to an authorization.'));
        }

        return $grant;
    }

    /**
     * Whether the signed RFC 9068 `scope` (§2.2.3), League's `scopes` list and the token row's
     * stored scopes all say exactly laravel/mcp's `mcp:use`: a token whose representations
     * disagree is refused. The grant row's API-key scopes authorize the call in
     * {@see ApiKeyAuthenticatorService::authorizeCredential()}.
     *
     * @param  array<string, mixed>  $claims  typed by hasAccessTokenProfile()
     */
    private function hasWireScope(array $claims, Token $token): bool
    {
        $expected = [McpOAuthServerService::WIRE_SCOPE];
        $signedScope = $claims['scope'] ?? null;

        return is_string($signedScope)
            && self::scopeSetOf(explode(' ', $signedScope)) === $expected
            && self::scopeSetOf($claims['scopes'] ?? null) === $expected
            && self::scopeSetOf($token->getAttribute('scopes')) === $expected;
    }

    /**
     * A JSON list of non-empty strings as a sorted set; null for anything else.
     *
     * @return list<non-empty-string>|null
     */
    private static function scopeSetOf(mixed $scopes): ?array
    {
        if (! is_array($scopes) || ! array_is_list($scopes)) {
            return null;
        }

        $set = [];

        foreach ($scopes as $scope) {
            if (! self::isNonEmptyString($scope)) {
                return null;
            }

            $set[$scope] = $scope;
        }

        sort($set);

        return $set;
    }
}
