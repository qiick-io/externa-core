<?php

declare(strict_types=1);

use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\OAuthBlockedRedirectHost;
use App\Models\Role;
use App\Models\User;
use App\Providers\McpOAuthServiceProvider;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Mcp\McpOAuthRedirectUriService;
use App\Services\Mcp\McpOAuthRefreshTokenRepositoryService;
use App\Services\Mcp\McpOAuthServerService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Request;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Tests\Support\McpOAuthTestHelpers as OAuth;

/**
 * Independent re-review blockers on #815/#816: each case reproduces the probe that failed,
 * then asserts the fix.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->withoutVite();
    // Client registration opens with the first account of the install.
    User::factory()->create();
    OAuth::enableOAuth();
});

it('lets an instance super-admin grant a non-super-admin role and call /mcp with that grant', function (): void {
    $adminRole = Role::query()->where('name', RoleEnum::Admin->value)->sole();
    $superAdmin = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
    $superAdmin->syncRoles([RoleEnum::SuperAdmin->value]);

    $issued = OAuth::issueAccessToken($this, $superAdmin, [
        'scopes' => ['collections:read'],
        'role_id' => $adminRole->id,
    ]);

    expect($issued['grant']->role_id)->toBe($adminRole->id)
        ->and(in_array($adminRole->id, app(EffectivePermissionResolverService::class)->effectiveRoleIds($superAdmin), true))->toBeFalse();

    OAuth::mcpRequest($this, $issued['access_token'])->assertOk();
});

it('keeps a plain resource-scoped API key working when the owner cannot grant that scope', function (): void {
    $owner = User::factory()->create(['is_active' => true]);
    $owner->givePermissionTo(PermissionEnum::CanUseAi->value);
    $role = Role::query()->create([
        'name' => 'mcp-key-with-narrow-scope-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $secret = ApiKey::generateSecret();
    ApiKey::query()->create([
        'name' => 'Legacy key',
        'key_prefix' => $secret['prefix'],
        'key_hash' => $secret['hash'],
        'role_id' => $role->id,
        'owner_id' => $owner->id,
        'created_by' => $owner->id,
        'scopes' => ['collections:read'],
    ]);

    expect(app(EffectivePermissionResolverService::class)
        ->canGrantScope($owner, ApiKeyScopeEnum::CollectionsRead))->toBeFalse();

    OAuth::mcpRequest($this, $secret['plain'])->assertOk();
});

it('refuses non-ASCII redirect hosts at registration (clients must use punycode)', function (string $redirectUri): void {
    OAuthBlockedRedirectHost::query()->create(['host' => 'evil.com']);

    $this->postJson('/oauth/register', [
        'client_name' => 'IDN bypass probe',
        'redirect_uris' => [$redirectUri],
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');

    expect(Client::query()->count())->toBe(0);
})->with([
    'fullwidth letters' => ['https://ｅｖｉｌ.com/cb'],
    'combining accent' => ['https://évil.com/cb'],
    'uppercase É' => ['https://Évil.com/cb'],
    'subdomain of fullwidth' => ['https://sub.ｅｖｉｌ.com/cb'],
]);

it('refuses the NFC punycode form when that ASCII host is blocked', function (): void {
    OAuthBlockedRedirectHost::query()->create(['host' => 'xn--vil-9la.com']);

    $this->postJson('/oauth/register', [
        'client_name' => 'NFC punycode',
        'redirect_uris' => ['https://xn--vil-9la.com/cb'],
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
});

it('stores a blocked Unicode host as ASCII and matches the punycode form', function (): void {
    $adminRole = Role::query()->create([
        'name' => 'mcp-idn-admin-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $adminRole->syncPermissions([PermissionEnum::CanManageApiKeys->value]);
    $admin = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
    $admin->syncRoles([$adminRole]);

    $this->actingAs($admin)
        ->post('/settings/mcp-oauth-clients/blocked-hosts', ['host' => 'évil.com'])
        ->assertRedirect();

    expect(OAuthBlockedRedirectHost::query()->where('host', 'xn--vil-9la.com')->exists())->toBeTrue()
        ->and(OAuthBlockedRedirectHost::query()->where('host', 'évil.com')->exists())->toBeFalse()
        ->and(app(McpOAuthRedirectUriService::class)->normalizeHost('évil.com'))->toBe('xn--vil-9la.com');

    $this->postJson('/oauth/register', [
        'client_name' => 'Punycode form',
        'redirect_uris' => ['https://xn--vil-9la.com/cb'],
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
});

it('refuses redirect URIs that hide a blocked host behind another spelling', function (string $redirectUri): void {
    foreach (['evil.com', '1.2.3.4', '2001:db8::1'] as $host) {
        OAuthBlockedRedirectHost::query()->create(['host' => $host]);
    }

    expect(app(McpOAuthRedirectUriService::class)->clientHasBlockedRedirectHost(
        new Client(['redirect_uris' => [$redirectUri]]),
    ))->toBeTrue();
})->with([
    'https:///evil.com/cb',
    'https:/evil.com/cb',
    'https:evil.com/cb',
    'https://evil.com\\@good.com/cb',
    'https://[2001:0db8:0:0::1]/cb',
    'https://[::ffff:1.2.3.4]/cb',
    'https://[::ffff:102:304]/cb',
    'https://16909060/cb',
    'https://0x1020304/cb',
    'https://01.02.03.04/cb',
    'https://1.2.772/cb',
]);

it('refuses to register a redirect URI whose host browsers read differently', function (string $redirectUri): void {
    expect(app(McpOAuthRedirectUriService::class)->isAcceptableForRegistration($redirectUri))->toBeFalse();
})->with([
    'https:///evil.com/cb',
    'https:evil.com/cb',
    'https://evil.com\\@good.com/cb',
    'https://16909060/cb',
    'https://01.02.03.04/cb',
]);

it('keeps accepting ordinary redirect URIs', function (string $redirectUri): void {
    $service = app(McpOAuthRedirectUriService::class);

    expect($service->isAcceptableForRegistration($redirectUri))->toBeTrue()
        ->and($service->clientHasBlockedRedirectHost(new Client(['redirect_uris' => [$redirectUri]])))->toBeFalse();
})->with([
    'https://claude.ai/api/mcp/auth_callback',
    'https://1.2.3.4:8443/cb',
    'http://127.0.0.1:33418/cb',
    'http://[::1]:33418/cb',
    'http://localhost:6274/oauth/callback',
    'cursor://anysphere.cursor-deeplink/mcp/auth',
    'com.example.app:/callback',
]);

it('preserves the requested loopback port through consent and code exchange', function (string $registeredUri, string $redirectUri): void {
    $role = Role::query()->create([
        'name' => 'mcp-loopback',
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $role->syncPermissions([PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);
    $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
    $user->syncRoles([$role]);

    $clientId = OAuth::registerClient($this, $registeredUri);
    $pkce = OAuth::pkcePair();
    $consentPage = OAuth::openConsent($this, $user, $clientId, $pkce['challenge'], 'mcp:use', [
        'redirect_uri' => $redirectUri,
    ])->assertOk();
    $clientRedirect = OAuth::approve($this, $consentPage, [
        'scopes' => ['collections:read'],
        'role_id' => $role->id,
    ])->assertRedirect();

    expect((string) $clientRedirect->headers->get('Location'))->toStartWith($redirectUri.(str_contains($redirectUri, '?') ? '&' : '?'));

    $code = OAuth::codeFrom($clientRedirect);

    OAuth::exchangeCode($this, $clientId, $code, $pkce['verifier'], [
        'redirect_uri' => str_replace(':49152/', ':49153/', $redirectUri),
    ])->assertBadRequest()->assertJsonPath('error', 'invalid_request');

    $accessToken = (string) OAuth::exchangeCode($this, $clientId, $code, $pkce['verifier'], [
        'redirect_uri' => $redirectUri,
    ])->assertOk()->json('access_token');
    auth()->forgetGuards();

    expect(app(McpOAuthRedirectUriService::class)->normalizeHost('[::1]'))->toBe('::1')
        ->and(app(McpOAuthRedirectUriService::class)->clientHasBlockedRedirectHost(
            Client::query()->findOrFail($clientId),
        ))->toBeFalse();

    OAuth::mcpRequest($this, $accessToken)->assertOk();
})->with([
    'localhost without a registered port' => ['http://localhost/cb?mode=native', 'http://localhost:49152/cb?mode=native'],
    'IPv4 with a registered port' => ['http://127.0.0.1:3000/cb', 'http://127.0.0.1:49152/cb'],
    'IPv6 with a registered port' => ['http://[::1]:3000/cb', 'http://[::1]:49152/cb'],
    'IPv6 exact match' => ['http://[::1]:49152/cb', 'http://[::1]:49152/cb'],
]);

it('refuses redirect URIs that do not match a registered redirect', function (string $registeredUri, string $redirectUri): void {
    config(['mcp.redirect_domains' => ['*']]);
    $clientId = OAuth::registerClient($this, $registeredUri);
    $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);

    OAuth::openConsent($this, $user, $clientId, OAuth::pkcePair()['challenge'], 'mcp:use', [
        'redirect_uri' => $redirectUri,
    ])->assertClientError()->assertHeaderMissing('Location');
})->with([
    'path' => ['http://localhost/cb', 'http://localhost:49152/other'],
    'query' => ['http://localhost/cb?value=1', 'http://localhost:49152/cb?value=2'],
    'empty query' => ['http://127.0.0.1/cb', 'http://127.0.0.1:49152/cb?'],
    'host' => ['http://localhost/cb', 'http://127.0.0.1:49152/cb'],
    'scheme' => ['http://localhost/cb', 'https://localhost:49152/cb'],
    'HTTPS loopback port' => ['https://localhost/cb', 'https://localhost:49152/cb'],
    'remote port' => ['https://app.example.test/cb', 'https://app.example.test:49152/cb'],
    'userinfo' => ['http://localhost/cb', 'http://user:pass@localhost:49152/cb'],
    'at sign in authority' => ['http://localhost/cb', 'http://localhost:49152@app.example.test/cb'],
    'backslash in authority' => ['http://localhost/cb', 'http://localhost:49152\\cb'],
    'encoded host' => ['http://127.0.0.1/cb', 'http://%31%32%37.0.0.1:49152/cb'],
]);

it('applies the blocked-host check when the client id arrives only via HTTP Basic', function (): void {
    $clientId = OAuth::registerClient($this);
    $client = Client::query()->findOrFail($clientId);
    $client->forceFill(['redirect_uris' => ['https://ｅｖｉｌ.com/cb']])->save();

    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => 'not-a-token',
        'resource' => OAuth::resource(),
    ], [
        'HTTP_AUTHORIZATION' => 'Basic '.base64_encode($clientId.':'),
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_client');
});

it('refuses authorize and token when an existing client has a non-ASCII redirect host', function (): void {
    $role = Role::query()->create([
        'name' => 'mcp-nonascii-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $role->syncPermissions([PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);
    $user = User::factory()->create(['is_active' => true, 'email_verified_at' => now()]);
    $user->syncRoles([$role]);

    $clientId = OAuth::registerClient($this);
    $client = Client::query()->findOrFail($clientId);
    $client->forceFill(['redirect_uris' => ['https://ｅｖｉｌ.com/cb']])->save();

    $pkce = OAuth::pkcePair();

    $this->actingAs($user)
        ->get(OAuth::authorizationUrl($clientId, $pkce['challenge'], 'mcp:use', [
            'redirect_uri' => 'https://ｅｖｉｌ.com/cb',
        ]))
        ->assertStatus(400);

    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => 'not-a-token',
        'client_id' => $clientId,
        'resource' => OAuth::resource(),
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_client');
});

it('revokes the token family when concurrent refreshers race on the same refresh token', function (): void {
    $role = Role::query()->create([
        'name' => 'mcp-race-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $role->syncPermissions([PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);
    $user = User::factory()->create(['is_active' => true]);
    $user->syncRoles([$role]);

    $issued = OAuth::issueAccessToken($this, $user, [
        'scopes' => ['collections:read'],
        'role_id' => $role->id,
    ]);

    $accessToken = Token::query()->where('api_key_id', $issued['grant']->id)->sole();
    $refreshToken = RefreshToken::query()->where('access_token_id', $accessToken->id)->sole();
    $repository = app(McpOAuthRefreshTokenRepositoryService::class);

    // Winner of the race: atomic UPDATE … WHERE revoked = 0 succeeds.
    $repository->revokeRefreshToken((string) $refreshToken->id);
    expect($refreshToken->fresh()->revoked)->toBeTrue()
        ->and($issued['grant']->fresh()->isRevoked())->toBeFalse();

    // Loser: zero rows updated → reuse → revoke the family.
    $repository->revokeRefreshToken((string) $refreshToken->id);

    expect($issued['grant']->fresh()->isRevoked())->toBeTrue()
        ->and(Token::query()->where('api_key_id', $issued['grant']->id)->where('revoked', false)->count())->toBe(0);
});

it('does not revoke a new grant when an old refresh token from a prior consent is reused', function (): void {
    $role = Role::query()->create([
        'name' => 'mcp-reconsent-'.uniqid(),
        'guard_name' => 'web',
        'is_system' => false,
        'is_assignable' => true,
    ]);
    $role->syncPermissions([PermissionEnum::CanUseAi->value, ...allCollectionPermissions()]);
    $user = User::factory()->create(['is_active' => true]);
    $user->syncRoles([$role]);

    $first = OAuth::issueAccessToken($this, $user, [
        'scopes' => ['collections:read'],
        'role_id' => $role->id,
    ]);
    $oldRefresh = $first['refresh_token'];

    $pkce = OAuth::pkcePair();
    $consentPage = OAuth::openConsent($this, $user, $first['client_id'], $pkce['challenge'], 'mcp:read');
    $clientRedirect = OAuth::approve($this, $consentPage, ['scopes' => ['collections:read'], 'role_id' => $role->id]);
    $secondAccess = (string) OAuth::exchangeCode($this, $first['client_id'], OAuth::codeFrom($clientRedirect), $pkce['verifier'])
        ->assertOk()
        ->json('access_token');
    auth()->forgetGuards();

    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'refresh_token' => $oldRefresh,
        'client_id' => $first['client_id'],
        'resource' => OAuth::resource(),
    ])->assertStatus(400);

    $activeGrant = ApiKey::query()
        ->where('oauth_client_id', $first['client_id'])
        ->whereNull('revoked_at')
        ->sole();

    expect($first['grant']->fresh()->isRevoked())->toBeTrue()
        ->and($first['grant']->fresh()->revoked_by)->toBe($user->id)
        ->and($activeGrant->id)->not->toBe($first['grant']->id)
        ->and($activeGrant->scopes)->toBe(['collections:read']);

    OAuth::mcpRequest($this, $secondAccess)->assertOk();
});

it('unmaps IPv4-mapped, IPv4-compatible and NAT64 IPv6 addresses before building throttle keys', function (string $remoteAddr): void {
    $request = Request::create('/', 'POST', server: ['REMOTE_ADDR' => $remoteAddr]);
    $plain = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '203.0.113.50']);

    expect(McpOAuthServiceProvider::clientThrottleKey($request))
        ->toBe(McpOAuthServiceProvider::clientThrottleKey($plain))
        ->toBe('203.0.113.50');
})->with([
    'ipv4-mapped' => ['::ffff:203.0.113.50'],
    'ipv4-compatible' => ['::203.0.113.50'],
    'nat64 well-known' => ['64:ff9b::203.0.113.50'],
]);

it('advertises discovery URLs from config app.url even when the Host header differs', function (): void {
    config([
        'app.url' => 'https://configured.example',
        'mcp.authorization_server' => 'https://configured.example',
    ]);

    $this->withServerVariables(['HTTP_HOST' => 'spoofed.example'])
        ->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJson([
            'resource' => 'https://configured.example/mcp',
            'authorization_servers' => ['https://configured.example'],
        ]);

    $this->withServerVariables(['HTTP_HOST' => 'spoofed.example'])
        ->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJson([
            'issuer' => 'https://configured.example',
            'authorization_endpoint' => 'https://configured.example/oauth/authorize',
            'token_endpoint' => 'https://configured.example/oauth/token',
        ]);
});

it('treats world-readable Passport key files as missing and answers 503', function (): void {
    $privatePath = Passport::keyPath('oauth-private.key');
    $publicPath = Passport::keyPath('oauth-public.key');
    $keyPair = (function (): array {
        $privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        assert($privateKey !== false);
        openssl_pkey_export($privateKey, $privatePem);
        $details = openssl_pkey_get_details($privateKey);
        assert(is_array($details));

        return ['private' => (string) $privatePem, 'public' => (string) $details['key']];
    })();

    file_put_contents($privatePath, $keyPair['private']);
    file_put_contents($publicPath, $keyPair['public']);
    chmod($privatePath, 0644);
    chmod($publicPath, 0644);

    config([
        'passport.private_key' => null,
        'passport.public_key' => null,
    ]);

    expect(app(McpOAuthServerService::class)->hasPassportKeys())->toBeFalse();

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertStatus(503)
        ->assertJsonPath('error', 'temporarily_unavailable');

    @unlink($privatePath);
    @unlink($publicPath);
});
