<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Models\ApiKey;
use App\Models\Role;
use App\Models\User;
use App\Services\Mcp\McpOAuthServerService;
use Database\Seeders\PermissionSeeder;
use Laravel\Passport\Bridge\AccessToken;
use Laravel\Passport\Bridge\Client as BridgeClient;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use League\OAuth2\Server\CryptKey;
use Tests\Support\McpOAuthTestHelpers as OAuth;

/**
 * RFC 9068 access tokens at the MCP endpoint (Team Leader item 229): what the token endpoint
 * issues, and what `/mcp` refuses. Tokens issued before the profile are refused once; the client
 * refreshes and carries on.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
    OAuth::enableOAuth();

    $this->role = Role::query()->create([
        'name' => 'mcp-oauth-profile-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $this->role->syncPermissions([PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);

    $this->user = User::factory()->create(['is_active' => true]);
    $this->user->syncRoles([$this->role]);
});

/**
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function decodeAccessToken(string $jwt): array
{
    [$header, $payload] = explode('.', $jwt);
    $decode = static fn (string $segment): array => json_decode(base64_decode(strtr($segment, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);

    return [$decode($header), $decode($payload)];
}

/**
 * A token row bound to the grant, as `BindMcpAccessTokenAction` writes it.
 *
 * @param  list<string>  $scopes
 */
function bindTokenRow(string $tokenId, User $user, ApiKey $grant, array $scopes = ['mcp:use']): void
{
    Token::query()->forceCreate([
        'id' => $tokenId,
        'user_id' => $user->id,
        'client_id' => $grant->oauth_client_id,
        'scopes' => $scopes,
        'revoked' => false,
        'expires_at' => now()->addHour(),
        'api_key_id' => $grant->id,
        'audience' => OAuth::resource(),
    ]);
}

/**
 * Signs exactly these header and payload members with the server's key, so a test controls
 * every JSON type (the JWT builder would normalise them).
 *
 * @param  array<string, mixed>  $header
 * @param  array<string, mixed>|object  $payload
 */
function signRawAccessToken(array $header, array|object $payload): string
{
    $encode = static fn (mixed $value): string => rtrim(strtr(base64_encode(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    $signingInput = $encode(['alg' => 'RS256', ...$header]).'.'.$encode($payload);
    openssl_sign($signingInput, $signature, (string) config('passport.private_key'), OPENSSL_ALGO_SHA256);

    return $signingInput.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
}

/**
 * The claims this server signs, bound to a fresh token row for `$grant`.
 *
 * @param  list<string>  $rowScopes
 * @return array<string, mixed>
 */
function profileClaims(User $user, ApiKey $grant, array $rowScopes = ['mcp:use']): array
{
    $tokenId = bin2hex(random_bytes(40));
    bindTokenRow($tokenId, $user, $grant, $rowScopes);

    return [
        'iss' => app(McpOAuthServerService::class)->issuer(),
        'aud' => OAuth::resource(),
        'jti' => $tokenId,
        'iat' => time(),
        'nbf' => time(),
        'exp' => time() + 3600,
        'sub' => (string) $user->id,
        'client_id' => (string) $grant->oauth_client_id,
        'scope' => 'mcp:use',
        'scopes' => ['mcp:use'],
    ];
}

it('issues RFC 9068 access tokens at the code exchange and at refresh', function (): void {
    $issued = OAuth::issueAccessToken($this, $this->user, ['scopes' => ['collections:read'], 'role_id' => $this->role->id]);
    $refreshed = $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $issued['refresh_token'],
        'client_id' => $issued['client_id'],
        'resource' => OAuth::resource(),
    ])->assertOk()->json('access_token');

    foreach ([$issued['access_token'], $refreshed] as $accessToken) {
        [$header, $claims] = decodeAccessToken($accessToken);

        expect($header['typ'])->toBe('at+jwt')
            ->and($claims['iss'])->toBe(rtrim((string) config('app.url'), '/'))
            ->and($claims['aud'])->toBe(OAuth::resource())
            ->and($claims['client_id'])->toBe($issued['client_id'])
            ->and($claims['sub'])->toBe((string) $this->user->id)
            ->and($claims['scope'])->toBe('mcp:use')
            ->and($claims['jti'])->toBeString()->not->toBe('')
            ->and($claims['exp'])->toBeGreaterThan($claims['iat']);
    }

    OAuth::mcpRequest($this, $refreshed)->assertOk();
});

it('refuses an access token issued before RFC 9068 once, and the client refreshes', function (): void {
    $issued = OAuth::issueAccessToken($this, $this->user, ['scopes' => ['collections:read'], 'role_id' => $this->role->id]);
    /** @var Client $client */
    $client = Client::query()->findOrFail($issued['client_id']);

    // Passport's own entity: what this server signed before the upgrade (`typ: JWT`, `aud` the
    // client), for the very row the client's refresh token belongs to.
    $legacy = new AccessToken((string) $this->user->id, [new Scope('mcp:use')], new BridgeClient((string) $client->getKey(), $client->name, $client->redirect_uris));
    $legacy->setIdentifier(decodeAccessToken($issued['access_token'])[1]['jti']);
    $legacy->setExpiryDateTime(new DateTimeImmutable('+1 hour'));
    $legacy->setPrivateKey(new CryptKey((string) config('passport.private_key'), null, false));
    expect(RefreshToken::query()->where('access_token_id', $legacy->getIdentifier())->exists())->toBeTrue();

    $refused = OAuth::mcpRequest($this, $legacy->toString());
    $refused->assertStatus(401)->assertJsonPath('error', 'invalid_token');
    expect($refused->headers->get('WWW-Authenticate'))->toContain('error="invalid_token"');

    $refreshed = $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $issued['refresh_token'],
        'client_id' => $issued['client_id'],
        'resource' => OAuth::resource(),
    ])->assertOk()->json('access_token');

    OAuth::mcpRequest($this, $refreshed)->assertOk();
});

it('accepts a signed token with the profile', function (Closure $change): void {
    $issued = OAuth::issueAccessToken($this, $this->user, ['scopes' => ['collections:read'], 'role_id' => $this->role->id]);
    [$header, $claims] = $change(['typ' => 'at+jwt'], profileClaims($this->user, $issued['grant']));

    OAuth::mcpRequest($this, signRawAccessToken($header, $claims))->assertOk();
})->with([
    'as issued' => static fn (array $header, array $claims): array => [$header, $claims],
    'typ as a full media type in another case' => static fn (array $header, array $claims): array => [['typ' => 'Application/AT+JWT'], $claims],
    'aud as a list holding the resource' => static fn (array $header, array $claims): array => [$header, [...$claims, 'aud' => ['https://other.example/api', OAuth::resource()]]],
]);

it('refuses a signed token that breaks the profile with invalid_token, never a 500', function (Closure $change): void {
    $issued = OAuth::issueAccessToken($this, $this->user, ['scopes' => ['collections:read'], 'role_id' => $this->role->id]);
    [$header, $claims] = $change(['typ' => 'at+jwt'], profileClaims($this->user, $issued['grant']), $issued['grant']);

    $response = OAuth::mcpRequest($this, signRawAccessToken($header, $claims));

    $response->assertStatus(401)->assertJsonPath('error', 'invalid_token');
    $response->assertJsonPath('message', 'The access token is not valid.');
})->with([
    'typ JWT' => static fn (array $header, array $claims): array => [['typ' => 'JWT'], $claims],
    'typ missing' => static fn (array $header, array $claims): array => [[], $claims],
    'typ not a string' => static fn (array $header, array $claims): array => [['typ' => ['at+jwt']], $claims],
    'typ suffixed' => static fn (array $header, array $claims): array => [['typ' => 'at+jwt2'], $claims],
    'iss another issuer' => static fn (array $header, array $claims): array => [$header, [...$claims, 'iss' => 'https://other.example']],
    'iss missing' => static fn (array $header, array $claims): array => [$header, array_diff_key($claims, ['iss' => true])],
    'aud another resource' => static fn (array $header, array $claims): array => [$header, [...$claims, 'aud' => 'https://other.example/mcp']],
    'aud the client id' => static fn (array $header, array $claims, ApiKey $grant): array => [$header, [...$claims, 'aud' => (string) $grant->oauth_client_id]],
    'aud missing' => static fn (array $header, array $claims): array => [$header, array_diff_key($claims, ['aud' => true])],
    'aud empty list' => static fn (array $header, array $claims): array => [$header, [...$claims, 'aud' => []]],
    'aud list with a number' => static fn (array $header, array $claims): array => [$header, [...$claims, 'aud' => [OAuth::resource(), 1]]],
    'aud list with an empty string' => static fn (array $header, array $claims): array => [$header, [...$claims, 'aud' => [OAuth::resource(), '']]],
    'aud an object' => static fn (array $header, array $claims): array => [$header, (object) [...$claims, 'aud' => (object) ['0' => OAuth::resource()]]],
    'jti missing' => static fn (array $header, array $claims): array => [$header, array_diff_key($claims, ['jti' => true])],
    'jti a number' => static fn (array $header, array $claims): array => [$header, [...$claims, 'jti' => 42]],
    'exp missing' => static fn (array $header, array $claims): array => [$header, array_diff_key($claims, ['exp' => true])],
    'exp a numeric string' => static fn (array $header, array $claims): array => [$header, [...$claims, 'exp' => (string) (time() + 3600)]],
    'iat missing' => static fn (array $header, array $claims): array => [$header, array_diff_key($claims, ['iat' => true])],
    'sub a list' => static fn (array $header, array $claims): array => [$header, [...$claims, 'sub' => [$claims['sub']]]],
    'sub an object' => static fn (array $header, array $claims): array => [$header, [...$claims, 'sub' => (object) ['id' => $claims['sub']]]],
    'nbf a numeric string' => static fn (array $header, array $claims): array => [$header, [...$claims, 'nbf' => (string) (time() - 60)]],
    'scopes missing' => static fn (array $header, array $claims): array => [$header, array_diff_key($claims, ['scopes' => true])],
    'scopes a string' => static fn (array $header, array $claims): array => [$header, [...$claims, 'scopes' => 'mcp:use']],
    'scopes with a list member' => static fn (array $header, array $claims): array => [$header, [...$claims, 'scopes' => [['mcp:use']]]],
    'scopes an object' => static fn (array $header, array $claims): array => [$header, [...$claims, 'scopes' => (object) ['0' => 'mcp:use']]],
    'sub missing' => static fn (array $header, array $claims): array => [$header, array_diff_key($claims, ['sub' => true])],
    'client_id missing' => static fn (array $header, array $claims): array => [$header, array_diff_key($claims, ['client_id' => true])],
    'client_id another client' => static fn (array $header, array $claims): array => [$header, [...$claims, 'client_id' => '00000000-0000-4000-8000-000000000000']],
    'scope missing' => static fn (array $header, array $claims): array => [$header, array_diff_key($claims, ['scope' => true])],
]);

it('refuses a token whose scope representations disagree', function (array $rowScopes, Closure $change): void {
    $issued = OAuth::issueAccessToken($this, $this->user, ['scopes' => ['collections:read'], 'role_id' => $this->role->id]);
    $claims = $change(profileClaims($this->user, $issued['grant'], $rowScopes));

    $response = OAuth::mcpRequest($this, signRawAccessToken(['typ' => 'at+jwt'], $claims));

    $response->assertStatus(401)->assertJsonPath('error', 'invalid_token');
    $response->assertJsonPath('message', 'The access token no longer matches what was authorized. Authorize the client again.');
})->with([
    'signed scope without mcp:use' => [['mcp:use'], static fn (array $claims): array => [...$claims, 'scope' => 'collections:read']],
    'signed scope with another scope too' => [['mcp:use'], static fn (array $claims): array => [...$claims, 'scope' => 'mcp:use collections:write']],
    'signed scope with a double space' => [['mcp:use'], static fn (array $claims): array => [...$claims, 'scope' => 'mcp:use  mcp:use']],
    'scopes list without mcp:use' => [['mcp:use'], static fn (array $claims): array => [...$claims, 'scopes' => ['collections:read']]],
    'token row without mcp:use' => [['collections:read'], static fn (array $claims): array => $claims],
    'token row with another scope too' => [['mcp:use', 'collections:write'], static fn (array $claims): array => $claims],
]);
