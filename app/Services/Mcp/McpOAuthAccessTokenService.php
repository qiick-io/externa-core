<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Providers\McpOAuthServiceProvider;
use DateTimeImmutable;
use Laravel\Passport\Bridge\AccessToken;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use RuntimeException;
use SensitiveParameter;

/**
 * Passport's access token entity for the MCP endpoint, signed with the RFC 9068 profile
 * (registered in {@see McpOAuthServiceProvider}). Every Passport token Externa
 * issues is an MCP token: the token endpoint only accepts the MCP resource (RFC 8707), and
 * `BindMcpAccessTokenAction` records that same audience on the row.
 *
 * - Header `typ: at+jwt` (RFC 9068 §2.1).
 * - `iss` the issuer, `aud` the MCP resource, `client_id` the Passport client, `scope` the
 *   space-separated wire scope (RFC 9068 §2.2, §2.2.3). `sub`, `jti`, `iat`, `nbf`, `exp` and
 *   League's `scopes` list stay as Passport writes them.
 *
 * League's trait keeps the signing key private, so this class keeps its own copy to sign.
 */
final class McpOAuthAccessTokenService extends AccessToken
{
    public const string TYPE = 'at+jwt';

    private CryptKeyInterface $signingKey;

    public function setPrivateKey(#[SensitiveParameter] CryptKeyInterface $privateKey): void
    {
        $this->signingKey = $privateKey;
    }

    public function toString(): string
    {
        $contents = $this->signingKey->getKeyContents();

        if ($contents === '') {
            throw new RuntimeException('Private key is empty');
        }

        $oauthServer = app(McpOAuthServerService::class);
        $issuer = $oauthServer->issuer();

        // Unreachable while OAuth is ready (it requires a valid APP_URL), but never sign `iss: ""`.
        if ($issuer === '') {
            throw new RuntimeException('The OAuth issuer (APP_URL) is empty');
        }

        $clientIdentifier = $this->getClient()->getIdentifier();
        // The builder only signs; the verification key is never read here.
        $configuration = Configuration::forAsymmetricSigner(
            new Sha256,
            InMemory::plainText($contents, (string) $this->signingKey->getPassPhrase()),
            InMemory::plainText('empty', 'empty'),
        );
        $now = new DateTimeImmutable;

        return $configuration->builder()
            ->withHeader('typ', self::TYPE)
            ->issuedBy($issuer)
            ->permittedFor($oauthServer->resourceIdentifier())
            ->identifiedBy($this->getIdentifier())
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($this->getExpiryDateTime())
            ->relatedTo($this->getUserIdentifier() ?? $clientIdentifier)
            ->withClaim('client_id', $clientIdentifier)
            ->withClaim('scope', implode(' ', array_map(
                static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(),
                $this->getScopes(),
            )))
            ->withClaim('scopes', $this->getScopes())
            ->getToken($configuration->signer(), $configuration->signingKey())
            ->toString();
    }
}
