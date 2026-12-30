<?php

declare(strict_types=1);

use App\Ai\Support\SafeRemoteUrlValidator;
use App\Jobs\DeliverSlackOutboundNotifierJob;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Qiick\Oidc\Data\ProviderConfigurationData;
use Qiick\Oidc\Exceptions\IdentityProviderRequestException;
use Qiick\Oidc\Services\AuthorizationCodeFlowService;
use Qiick\Oidc\Testing\FakeIdentityProvider;
use Qiick\Outbound\Contracts\HostResolverContract;

/*
 * DNS rebinding: a name answers with a public address for the check and an internal one after it.
 * Every request must connect to the address that was checked. OutboundWebhookPinTest covers webhooks.
 */

beforeEach(function (): void {
    config(['webhooks.allow_private_hosts' => false, 'oidc.http.allow_private_hosts' => false]);
    $this->sentCurlOptions = [];
});

afterEach(fn () => SafeRemoteUrlValidator::resolveUsing(null));

it('sends Slack messages to the checked address', function (): void {
    Http::fake(function (HttpRequest $request, array $options) {
        $this->sentCurlOptions[] = $options['curl'][CURLOPT_CONNECT_TO] ?? null;

        return Http::response(['ok' => true]);
    });

    $answers = [['93.184.216.34'], ['169.254.169.254']];
    SafeRemoteUrlValidator::resolveUsing(function () use (&$answers): array {
        return array_shift($answers);
    });
    app(SettingsRepositoryService::class)->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'notifier_slack_webhook_url', 'https://rebind.example.com/slack');
    $job = new DeliverSlackOutboundNotifierJob('ping', 'hello');

    $job->handle(app(ProjectSettingsService::class));
    expect($this->sentCurlOptions)->toBe([['::93.184.216.34:443']]);

    // The next delivery checks again and is refused.
    $job->handle(app(ProjectSettingsService::class));
    expect($this->sentCurlOptions)->toHaveCount(1);
});

it('pins OIDC discovery to the checked address and refuses a changed answer on the next fetch', function (): void {
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('rebind.example.com')->twice()
        ->andReturn(['93.184.216.34'], ['169.254.169.254']);

    Http::fake(function (HttpRequest $request, array $options): null {
        $this->sentCurlOptions[] = $options['curl'][CURLOPT_CONNECT_TO] ?? null;

        return null;
    });
    FakeIdentityProvider::fake(issuer: 'https://rebind.example.com', hostResolver: $resolver);
    $flow = app(AuthorizationCodeFlowService::class);
    $configuration = new ProviderConfigurationData(
        issuer: 'https://rebind.example.com',
        clientId: 'laravel-app',
        clientSecret: 'fake-client-secret',
        redirectUri: route('oidc.callback'),
        scopes: ['openid'],
    );

    $flow->assertProviderIsUsable($configuration);
    expect($this->sentCurlOptions)->toBe([['::93.184.216.34:443']])
        ->and(fn () => $flow->assertProviderIsUsable($configuration))->toThrow(IdentityProviderRequestException::class, 'resolves to a disallowed address')
        ->and($this->sentCurlOptions)->toHaveCount(1);
});

it('pins the OIDC token request and refuses a changed answer on the next exchange', function (): void {
    $isRebound = false;
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('rebind.example.com')
        ->andReturnUsing(function () use (&$isRebound): array {
            return $isRebound ? ['169.254.169.254'] : ['93.184.216.34'];
        });

    Http::fake(function (HttpRequest $request, array $options): null {
        $this->sentCurlOptions[] = [$request->method(), $options['curl'][CURLOPT_CONNECT_TO] ?? null];

        return null;
    });
    $issuer = 'https://rebind.example.com';
    $identityProvider = FakeIdentityProvider::fake(issuer: $issuer, hostResolver: $resolver);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'oidc_enabled' => true,
        'oidc_issuer' => $issuer,
        'oidc_client_id' => 'laravel-app',
        'oidc_client_secret' => Crypt::encryptString('fake-client-secret'),
    ]);

    $flow = app(AuthorizationCodeFlowService::class);
    $session = app('session.store');
    $start = Request::create(route('oidc.redirect'));
    $start->setLaravelSession($session);
    $firstCallback = Request::create($identityProvider->authorize($flow->redirect($start)->getTargetUrl()));
    $firstCallback->setLaravelSession($session);
    $secondCallback = Request::create($identityProvider->authorize($flow->redirect($start)->getTargetUrl()));
    $secondCallback->setLaravelSession($session);

    expect($flow->handleCallback($firstCallback)->issuer)->toBe($issuer)
        ->and($this->sentCurlOptions)->toContain(['POST', ['::93.184.216.34:443']]);

    $sentRequests = $this->sentCurlOptions;
    $isRebound = true;
    expect(fn () => $flow->handleCallback($secondCallback))->toThrow(IdentityProviderRequestException::class, 'resolves to a disallowed address')
        ->and($this->sentCurlOptions)->toBe($sentRequests);
});
