<?php

declare(strict_types=1);

use App\Ai\Support\SafeRemoteUrlValidator;
use App\Jobs\DeliverSlackOutboundNotifierJob;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Support\Facades\Http;
use Qiick\Oidc\Exceptions\IdentityProviderRequestException;
use Qiick\Oidc\Factories\OidcOutboundStackFactory;
use Qiick\Oidc\Services\IdentityProviderHttpService;
use Qiick\Outbound\Contracts\HostResolverContract;

/*
 * DNS rebinding: a name answers with a public address for the check and an internal one after it.
 * Every request must connect to the address that was checked. OutboundWebhookPinTest covers webhooks.
 */

beforeEach(function (): void {
    config(['webhooks.allow_private_hosts' => false, 'oidc.http.allow_private_hosts' => false]);
    $this->sentCurlOptions = [];
    Http::fake(function ($request, array $options) {
        $this->sentCurlOptions[] = $options['curl'][CURLOPT_CONNECT_TO] ?? null;

        return Http::response(['ok' => true]);
    });
});

afterEach(fn () => SafeRemoteUrlValidator::resolveUsing(null));

it('sends Slack messages to the checked address', function (): void {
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

// Discovery and userinfo use getJson, the token request uses postForm.
it('sends OIDC requests to the checked address', function (Closure $send): void {
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('rebind.example.com')->twice()
        ->andReturn(['93.184.216.34'], ['169.254.169.254']);
    app()->instance(OidcOutboundStackFactory::HostResolverBinding, $resolver);
    $http = app(IdentityProviderHttpService::class);

    $send($http);
    expect($this->sentCurlOptions)->toBe([['::93.184.216.34:443']])
        ->and(fn () => $send($http))->toThrow(IdentityProviderRequestException::class)
        ->and($this->sentCurlOptions)->toHaveCount(1);
})->with([
    'discovery and userinfo' => [fn (IdentityProviderHttpService $http) => $http->getJson('https://rebind.example.com/.well-known/openid-configuration')],
    'token' => [fn (IdentityProviderHttpService $http) => $http->postForm('https://rebind.example.com/token', ['code' => 'x'])],
]);
