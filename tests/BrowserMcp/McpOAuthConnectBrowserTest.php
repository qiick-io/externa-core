<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use Pest\Browser\Playwright\Client;
use Pest\Browser\Playwright\Page;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

pest()->extend(TestCase::class);

const MCP_CONNECT_PASSWORD = 'Sienna-pavement-surprise-27!';
const MCP_CONNECT_CLIENT_NAME = 'DCR test client';
const MCP_CONNECT_CALLBACK = '/mcp-client/callback';
const MCP_CONNECT_PROTOCOL = '2025-11-25';

/**
 * The whole path of a remote MCP client on a new installation: setup link, first owner, client
 * registration, consent, identity confirmation, token, tools.
 *
 * shortcut: the client registers itself (DCR), use a client ID metadata document (CIMD) when
 * Externa adopts `qiick/laravel-mcp-oauth`. See docs/convention-exceptions.md.
 */
it('connects a self-registered client and lists tools as the first owner', function (bool $hasPasskey): void {
    // The browser job installs and upgrades a fresh SQLite database before running Pest.
    // Copy that baseline so each variant starts before the first owner exists.
    $installed = database_path('mcp-connect-baseline.sqlite');
    expect(is_file($installed))->toBeTrue('Copy the SQLite database from a fresh install and upgrade to database/mcp-connect-baseline.sqlite.');
    $database = tempnam(database_path(), 'mcp-connect.sqlite-');
    expect($database)->toBeString();

    try {
        expect(copy($installed, $database))->toBeTrue();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $database,
            'database.connections.sqlite.url' => null,
            'session.driver' => 'database',
            'cache.default' => 'database',
        ]);
        DB::purge('sqlite');
        expect(User::query()->exists())->toBeFalse();

        Route::get(MCP_CONNECT_CALLBACK, static fn (): string => 'MCP client received the authorization response.');

        $pending = visit('/setup')->withHost('localhost');
        $page = ($hasPasskey ? $pending->inDarkMode() : $pending->inLightMode())
            ->assertSee('php artisan externa:setup-link');
        $origin = $page->script('window.location.origin');
        config([
            'app.url' => $origin,
            // Set from APP_URL when the application starts, before the test server has its port.
            'mcp.authorization_server' => $origin,
            'passkeys.relying_party_id' => 'localhost',
            'passkeys.allowed_origins' => [$origin],
        ]);

        $setupLink = new BufferedOutput;
        expect(Artisan::call('externa:setup-link', outputBuffer: $setupLink))->toBe(0);
        expect(preg_match('~(/setup#token=[^\s]+)~', $setupLink->fetch(), $link))->toBe(1);

        // Pest's browser navigation helper strips fragments. Navigate with the issued link intact.
        $page->page()->goto($origin.$link[1]);
        $page->fill('first_name', 'First Owner')
            ->fill('email', 'owner@example.test')
            ->fill('password', MCP_CONNECT_PASSWORD)
            ->fill('password_confirmation', MCP_CONNECT_PASSWORD)
            ->press('Create organisation and owner')
            ->assertPathIs(route('dashboard', absolute: false));

        if ($hasPasskey) {
            // A passkey needs a verified email address, also for the first owner.
            $page->page()->goto($origin.route('profile.edit', absolute: false));
            $page->click('Click here to resend the verification email.')
                ->waitForText('A new verification link has been sent');
            $page->page()->goto(emailedVerificationLink());
            $page->assertPathIs(route('dashboard', absolute: false));

            addMcpVirtualAuthenticator($page->page());
            $page->page()->goto($origin.route('security.edit', absolute: false));
            $page->fill('password', MCP_CONNECT_PASSWORD)->click('[data-test="confirm-password-button"]')
                ->waitForText('Add passkey');
            $page->fill('[data-test="passkey-name-input"]', 'MCP test authenticator')
                ->click('[data-test="add-passkey-button"]');
            $page->waitForText('MCP test authenticator');
        }

        expect(User::query()->sole()->passkeys()->exists())->toBe($hasPasskey);

        $browser = $page->page();
        $protected = mcpClientRequest($browser, '/.well-known/oauth-protected-resource/mcp');
        $resource = $protected['body']['resource'];
        expect($resource)->toBe($origin.'/mcp');
        $discovery = mcpClientRequest($browser, '/.well-known/oauth-authorization-server')['body'];

        $callback = str_replace('localhost', '127.0.0.1', $origin).MCP_CONNECT_CALLBACK;
        $clientId = mcpClientRequest($browser, $discovery['registration_endpoint'], [
            'method' => 'POST',
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'body' => json_encode([
                'client_name' => MCP_CONNECT_CLIENT_NAME,
                'redirect_uris' => [$callback],
                'token_endpoint_auth_method' => 'none',
                'grant_types' => ['authorization_code', 'refresh_token'],
                'response_types' => ['code'],
            ], JSON_THROW_ON_ERROR),
        ], status: 201)['body']['client_id'];

        $verifier = bin2hex(random_bytes(32));
        $state = bin2hex(random_bytes(16));
        $page->navigate($discovery['authorization_endpoint'].'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $callback,
            'resource' => $resource,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'scope' => 'mcp:use',
            'state' => $state,
        ]))->waitForText(MCP_CONNECT_CLIENT_NAME)
            ->click('#role_id')->click('[role="option"]:has-text("admin")')
            ->click('[data-test="oauth-approve"]')->waitForText('Confirm it’s you');

        if ($hasPasskey) {
            $page->click('[role="alertdialog"] button[type="submit"]');
        } else {
            confirmBrowserIdentity($page->page(), MCP_CONNECT_PASSWORD);
        }

        $page->waitForText('MCP client received the authorization response.')->assertPathIs(MCP_CONNECT_CALLBACK);
        parse_str((string) parse_url($browser->url(), PHP_URL_QUERY), $response);
        expect($response['state'] ?? null)->toBe($state)
            ->and($response['iss'] ?? null)->toBe($origin)
            ->and($response['code'] ?? null)->toBeString()->not->toBeEmpty();

        // Return to the app origin so the browser can issue cookie-free HTTP client requests.
        $browser->goto($origin.MCP_CONNECT_CALLBACK);
        // A PHP-FPM server builds these again for each request. Pest keeps one application for the whole
        // test, where state left by the consent request could hide a fault in the token exchange.
        app()->forgetInstance(AuthorizationServer::class);
        app()->forgetInstance(ResourceServer::class);
        $token = mcpClientRequest($browser, $discovery['token_endpoint'], [
            'method' => 'POST',
            'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
            'body' => http_build_query([
                'grant_type' => 'authorization_code',
                'client_id' => $clientId,
                'code' => $response['code'],
                'redirect_uri' => $callback,
                'code_verifier' => $verifier,
                'resource' => $resource,
            ]),
        ])['body'];
        expect(strtolower($token['token_type']))->toBe('bearer')
            ->and(explode(' ', $token['scope']))->toContain('mcp:use');

        $headers = [
            'Authorization' => 'Bearer '.$token['access_token'],
            'Accept' => 'application/json, text/event-stream',
            'Content-Type' => 'application/json',
        ];
        $initialize = mcpClientRequest($browser, $resource, [
            'method' => 'POST',
            'headers' => $headers,
            'body' => json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => MCP_CONNECT_PROTOCOL,
                    'capabilities' => (object) [],
                    'clientInfo' => ['name' => MCP_CONNECT_CLIENT_NAME, 'version' => '1.0'],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);
        expect($initialize['body']['result']['serverInfo']['name'] ?? null)->toBeString();
        $headers['MCP-Protocol-Version'] = $initialize['body']['result']['protocolVersion'];
        if ($initialize['session'] !== null) {
            $headers['Mcp-Session-Id'] = $initialize['session'];
        }

        mcpClientRequest($browser, $resource, [
            'method' => 'POST',
            'headers' => $headers,
            'body' => '{"jsonrpc":"2.0","method":"notifications/initialized"}',
        ], status: 202);
        $tools = mcpClientRequest($browser, $resource, [
            'method' => 'POST',
            'headers' => $headers,
            'body' => '{"jsonrpc":"2.0","id":2,"method":"tools/list"}',
        ])['body'];
        expect(array_column($tools['result']['tools'] ?? [], 'name'))->toContain('list_collections');
    } finally {
        DB::purge('sqlite');
        unlink($database);
    }
})->with(['password-only owner' => false, 'passkey owner' => true]);

/** The link in the message that the owner received. */
function emailedVerificationLink(): string
{
    $transport = Mail::mailer('array')->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(ArrayTransport::class);
    $html = $transport->messages()->last()->getOriginalMessage()->getHtmlBody();
    expect(preg_match('~href="([^"]*/email/verify/[^"]+)"~', $html, $link))->toBe(1);

    return html_entity_decode($link[1]);
}

/** Use a real HTTP request without sending the signed-in owner's session cookie. */
function mcpClientRequest(Page $browser, string $url, array $options = [], int $status = 200): array
{
    $response = $browser->evaluate(<<<'JS'
        async ({url, options}) => {
            const response = await fetch(url, { ...options, credentials: 'omit' });
            const text = await response.text();
            const payload = response.headers.get('content-type')?.includes('text/event-stream')
                ? text.split(/\r?\n/).find(line => line.startsWith('data:'))?.slice(5)
                : text;
            return {
                status: response.status,
                body: payload ? JSON.parse(payload) : null,
                session: response.headers.get('Mcp-Session-Id')
            };
        }
        JS, ['url' => $url, 'options' => (object) $options]);
    expect($response['status'])->toBe($status, $url.' did not return HTTP '.$status.' ('.($response['body']['error'] ?? 'no error code').')');

    return $response;
}

/** Pest has no public CDP API. Keep the Playwright channel access confined to this helper. */
function addMcpVirtualAuthenticator(Page $page): void
{
    $client = Client::instance();
    $context = $page->context();
    $contextId = (new ReflectionProperty($context, 'guid'))->getValue($context);
    $pageId = (new ReflectionProperty($page, 'guid'))->getValue($page);
    $sessionId = null;

    foreach ($client->execute($contextId, 'newCDPSession', ['page' => ['guid' => $pageId]]) as $response) {
        $sessionId = $response['result']['session']['guid'] ?? $sessionId;
    }

    expect($sessionId)->toBeString();
    foreach ([
        'WebAuthn.enable' => (object) [],
        'WebAuthn.addVirtualAuthenticator' => ['options' => [
            'protocol' => 'ctap2',
            'transport' => 'internal',
            'hasResidentKey' => true,
            'hasUserVerification' => true,
            'isUserVerified' => true,
            'automaticPresenceSimulation' => true,
        ]],
    ] as $method => $params) {
        iterator_to_array($client->execute($sessionId, 'send', ['method' => $method, 'params' => $params]));
    }
}
