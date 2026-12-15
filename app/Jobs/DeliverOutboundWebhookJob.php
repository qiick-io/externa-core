<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Settings\ProjectSettingsService;
use App\Services\Webhooks\OutboundWebhookDeliveryLogService;
use App\Services\Webhooks\OutboundWebhookEndpointService;
use App\Services\Webhooks\OutboundWebhookSigningService;
use App\Services\Webhooks\OutboundWebhookTransportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Qiick\Outbound\Retry\RetrySchedule;
use Qiick\Outbound\Retry\SystemRandomizer;
use Qiick\Outbound\Ssrf\UnsafeUrl;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * POSTs a signed outbound webhook event to the project webhook URL.
 */
class DeliverOutboundWebhookJob implements ShouldQueue
{
    use Queueable;

    private const int RETRY_JITTER_SECONDS = 30;

    public int $timeout = 15;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $type,
        public readonly string $createdAt,
        public readonly array $data,
    ) {}

    public function tries(): int
    {
        return count(RetrySchedule::standardDelays()) + 1;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        $randomizer = new SystemRandomizer;

        return array_map(
            static fn (int $delay): int => RetrySchedule::withJitter($delay, self::RETRY_JITTER_SECONDS, $randomizer),
            RetrySchedule::standardDelays(),
        );
    }

    public function handle(
        ProjectSettingsService $projectSettings,
        OutboundWebhookEndpointService $endpoints,
        OutboundWebhookSigningService $signer,
        OutboundWebhookTransportService $transport,
    ): void {
        $endpoint = $endpoints->configured();
        if ($endpoint === null || $endpoint->isDisabled) {
            return;
        }

        $secret = $projectSettings->decryptSecret($endpoint->ciphertext);
        // Prefer refuse over empty-key HMAC (deterministic, false authenticity).
        if ($secret === null) {
            Log::warning('Outbound webhook delivery refused: signing secret empty', [
                'event_id' => $this->eventId,
                'type' => $this->type,
            ]);

            return;
        }

        // Cast so empty data is `{}` (not `[]`) for consumers expecting an object.
        $payload = json_encode([
            'id' => $this->eventId,
            'type' => $this->type,
            'created_at' => $this->createdAt,
            'data' => (object) $this->data,
        ], JSON_THROW_ON_ERROR);

        $timestamp = now()->getTimestamp();
        $webhook = $signer->sign(
            $this->eventId,
            $timestamp,
            $payload,
            $secret,
            $projectSettings->decryptSecret($endpoint->previousCiphertext),
        );

        try {
            $response = $transport->send($endpoint->url, $webhook, [
                'X-Externa-Signature' => 'sha256='.hash_hmac('sha256', $payload, $secret),
                'X-Externa-Signature-V2' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$payload, $secret),
                'X-Externa-Event-Id' => $this->eventId,
                'X-Externa-Timestamp' => (string) $timestamp,
            ]);
        } catch (UnsafeUrl $exception) {
            Log::warning('Outbound webhook delivery refused: SSRF guard', [
                'event_id' => $this->eventId,
                'type' => $this->type,
                'reason' => $exception->reason(),
            ]);

            return;
        }

        $status = $response->status();
        if ($response->successful()) {
            $this->recordOutcome(function (OutboundWebhookDeliveryLogService $log) use ($endpoints, $endpoint, $status): void {
                $log->recordSuccess($this->eventId, $this->type, $status, $this->attempts());
                $endpoints->recordReceiverOutcome($endpoint, $status);
            });

            return;
        }

        $isDisabled = $endpoints->recordReceiverOutcome($endpoint, $status);
        if ($isDisabled || $status === Response::HTTP_GONE) {
            $this->recordOutcome(fn (OutboundWebhookDeliveryLogService $log) => $log->recordFailure(
                $this->eventId,
                $this->type,
                $isDisabled ? "HTTP {$status}. Webhook paused. Save the integration settings to resume." : "HTTP {$status}.",
                $this->attempts(),
            ));

            return;
        }

        throw new RuntimeException(sprintf(
            'Outbound webhook delivery failed (%s): HTTP %s',
            $this->eventId,
            $status,
        ));
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('Outbound webhook delivery exhausted retries', [
            'event_id' => $this->eventId,
            'type' => $this->type,
            'message' => $exception?->getMessage(),
        ]);

        $this->recordOutcome(fn (OutboundWebhookDeliveryLogService $log) => $log->recordFailure(
            $this->eventId,
            $this->type,
            $exception?->getMessage(),
            $this->attempts(),
        ));
    }

    /**
     * Never let status bookkeeping fail (and retry) an already-delivered event.
     *
     * @param  callable(OutboundWebhookDeliveryLogService): void  $record
     */
    private function recordOutcome(callable $record): void
    {
        try {
            $record(app(OutboundWebhookDeliveryLogService::class));
        } catch (Throwable $exception) {
            Log::warning('Outbound webhook delivery status not recorded', [
                'event_id' => $this->eventId,
                'type' => $this->type,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
