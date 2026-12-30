<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Qiick\Outbound\Http\HttpRequestOptions;
use Qiick\Outbound\Http\OutboundRequest;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UrlGuardOptions;
use Qiick\Outbound\Webhooks\SignedWebhook;

/** Applies Externa's webhook URL policy at save time and again for each delivery. */
class OutboundWebhookTransportService
{
    public function __construct(
        private readonly RemoteUrlGuard $guard,
        private readonly PinnedHttpClient $http,
    ) {}

    public function validationError(string $url): ?string
    {
        $result = $this->guard->tryAuthorize($url, $this->urlOptions());

        return $result['ok'] ? null : $result['reason'];
    }

    /** @param array<string, string> $legacyHeaders */
    public function send(string $url, SignedWebhook $webhook, array $legacyHeaders): Response
    {
        $options = $this->urlOptions();
        if (! $options->httpsOnly && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'http') {
            Log::warning('HTTP outbound webhook endpoints are deprecated; configure an HTTPS URL', [
                'event_id' => $webhook->headers['webhook-id'],
            ]);
        }

        return $this->http->send(
            'POST',
            $url,
            static function (OutboundRequest $request) use ($webhook, $legacyHeaders): void {
                $request->withHeaders([...$legacyHeaders, ...$webhook->headers, 'User-Agent' => 'Externa-Webhooks/1.0'])
                    ->withBody($webhook->rawBody, 'application/json');
            },
            new HttpRequestOptions(urlOptions: $options),
        );
    }

    private function urlOptions(): UrlGuardOptions
    {
        return new UrlGuardOptions(
            httpsOnly: (bool) config('webhooks.https_only', false),
            allowPrivateHosts: (bool) config('webhooks.allow_private_hosts', false),
        );
    }
}
