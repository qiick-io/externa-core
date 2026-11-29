<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Ai\Support\SafeRemoteUrlValidator;
use App\Services\Settings\ProjectSettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * POST a short text payload to a Slack incoming webhook URL.
 */
class DeliverSlackOutboundNotifierJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 10;

    public function __construct(
        public readonly string $type,
        public readonly string $message,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 45];
    }

    public function handle(ProjectSettingsService $projectSettings): void
    {
        $url = $projectSettings->integrations()->notifierSlackWebhookUrl();
        if ($url === null) {
            return;
        }

        $authorized = SafeRemoteUrlValidator::authorizeOutboundWebhook($url);

        if ($ssrf = $authorized['error']) {
            Log::warning('Slack notifier delivery refused: SSRF guard', [
                'type' => $this->type,
                'reason' => $ssrf,
            ]);

            return;
        }

        // The endpoint URL carries the secret, and connection errors quote it: never let it reach logs or failed_jobs.
        try {
            $response = Http::timeout(5)
                ->connectTimeout(3)
                ->withoutRedirecting()
                ->withHeaders(['User-Agent' => 'Externa-Notifiers/1.0'])
                ->withOptions([
                    'curl' => [
                        CURLOPT_CONNECT_TO => $authorized['curl_connect_to'],
                    ],
                ])
                ->post($url, ['text' => $this->message]);
        } catch (ConnectionException) {
            throw new RuntimeException(sprintf('Slack notifier delivery failed (%s): connection error', $this->type));
        }

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Slack notifier delivery failed (%s): HTTP %s',
                $this->type,
                $response->status(),
            ));
        }
    }

    public function failed(?Throwable $exception): void
    {
        // Log the class only: a message from an unexpected exception may still quote the secret endpoint.
        Log::warning('Slack notifier delivery exhausted retries', [
            'type' => $this->type,
            'exception' => $exception !== null ? $exception::class : null,
        ]);
    }
}
