<?php

declare(strict_types=1);

use App\Ai\Support\SafeRemoteUrlValidator;
use App\Jobs\DeliverOutboundWebhookJob;
use App\Jobs\DeliverSlackOutboundNotifierJob;
use App\Services\Auth\OidcSocialiteFactoryService;
use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/*
 * DNS rebinding: a name answers with a public address for the check and an internal one after it.
 * Every request must connect to the address that was checked.
 */

const CHECKED_PIN = [CURLOPT_CONNECT_TO => ['::93.184.216.34:443']];

beforeEach(function (): void {
    config(['webhooks.allow_private_hosts' => false, 'services.oidc.allow_private_hosts' => false]);
    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'webhook_url' => 'https://rebind.example.com/hook',
        'webhook_secret' => ProjectSettingsService::encryptWebhookSecret('secret'),
        'notifier_slack_webhook_url' => 'https://rebind.example.com/slack',
        'oidc_enabled' => true,
        'oidc_issuer' => 'https://rebind.example.com',
        'oidc_client_id' => 'externa-app',
        'oidc_client_secret' => Crypt::encryptString('super-secret'),
    ]);

    $this->sentCurlOptions = [];
    Http::fake(function ($request, array $options) {
        $this->sentCurlOptions[] = $options['curl'] ?? null;

        return Http::response([
            'authorization_endpoint' => 'https://rebind.example.com/auth',
            'token_endpoint' => 'https://rebind.example.com/token',
            'userinfo_endpoint' => 'https://rebind.example.com/userinfo',
        ]);
    });
});

afterEach(fn () => SafeRemoteUrlValidator::resolveUsing(null));

/** Answers publicly for the given number of lookups and internally after that. */
function rebindAfter(int $publicLookups): void
{
    SafeRemoteUrlValidator::resolveUsing(function () use (&$publicLookups): array {
        return $publicLookups-- > 0 ? ['93.184.216.34'] : ['169.254.169.254'];
    });
}

it('sends webhooks and Slack messages to the checked address', function (object $job): void {
    rebindAfter(1);

    $job->handle(app(ProjectSettingsService::class));
    expect($this->sentCurlOptions)->toBe([CHECKED_PIN]);

    // The next delivery checks again and is refused.
    $job->handle(app(ProjectSettingsService::class));
    expect($this->sentCurlOptions)->toHaveCount(1);
})->with([
    'webhook' => fn () => new DeliverOutboundWebhookJob('evt_1', 'ping', '2026-12-24T00:00:00Z', []),
    'slack' => fn () => new DeliverSlackOutboundNotifierJob('ping', 'hello'),
]);

it('fetches OIDC discovery from the checked address and checks the token endpoint again', function (): void {
    // One lookup for the discovery request and one for each of the three endpoints in it.
    rebindAfter(4);

    $driver = app(OidcSocialiteFactoryService::class)->driver();
    expect($this->sentCurlOptions)->toBe([CHECKED_PIN])
        ->and(fn () => $driver->getAccessTokenResponse('code'))->toThrow(RuntimeException::class, 'OIDC endpoint is not allowed.');
});

it('sends OIDC token and userinfo requests to the checked address', function (): void {
    rebindAfter(1);
    $sentOptions = null;
    $send = app(OidcSocialiteFactoryService::class)->pinRequests(function ($request, array $options) use (&$sentOptions) {
        $sentOptions = $options;

        return Create::promiseFor(new Response);
    });

    $send(new Request('POST', 'https://rebind.example.com/token'), []);
    expect($sentOptions['curl'])->toBe(CHECKED_PIN);
});

it('keeps requests to the server origin of the environment as they are', function (): void {
    rebindAfter(0);
    config(['services.oidc.server_origin' => 'http://keycloak:8080']);
    app()->detectEnvironment(fn (): string => 'local');
    $send = app(OidcSocialiteFactoryService::class)->pinRequests(fn () => Create::promiseFor(new Response));

    expect($send(new Request('POST', 'http://keycloak:8080/token'), [])->wait()->getStatusCode())->toBe(200)
        ->and(fn () => $send(new Request('POST', 'http://other.example.com/token'), []))->toThrow(RuntimeException::class);
});

it('pins IPv4 first and writes IPv6 in brackets', function (array $addresses, string $pin): void {
    SafeRemoteUrlValidator::resolveUsing(fn (): array => $addresses);

    expect(SafeRemoteUrlValidator::pinnedCurlOptions(SafeRemoteUrlValidator::inspectOutboundWebhook('https://many.example.com:8443/hook')))
        ->toBe([CURLOPT_CONNECT_TO => [$pin]]);
})->with([
    [['2606:4700::1111', '93.184.216.34'], '::93.184.216.34:8443'],
    [['2606:4700::1111'], '::[2606:4700::1111]:8443'],
]);
