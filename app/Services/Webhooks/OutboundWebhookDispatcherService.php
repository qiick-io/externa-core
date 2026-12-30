<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Jobs\DeliverOutboundWebhookJob;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\File;
use App\Services\Notifiers\OutboundNotifierFanoutService;
use App\Services\Settings\ProjectSettingsService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Queues outbound domain events to the project webhook URL when configured.
 *
 * Bulk imports call {@see withoutWebhooks()} to avoid flooding the consumer.
 */
class OutboundWebhookDispatcherService
{
    /** Bound scoped, so the depth starts at zero in every request and queued job. */
    private int $suppressDepth = 0;

    public function __construct(
        private readonly ProjectSettingsService $projectSettings,
        private readonly OutboundNotifierFanoutService $notifierFanout,
        private readonly OutboundWebhookEndpointService $endpoints,
        private readonly OutboundWebhookDeliveryLogService $deliveryLog,
    ) {}

    /**
     * Run $callback with webhook emission suppressed (nestable).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutWebhooks(callable $callback): mixed
    {
        $dispatcher = app(self::class);
        $dispatcher->suppressDepth++;

        try {
            return $callback();
        } finally {
            $dispatcher->suppressDepth--;
        }
    }

    public static function suppressed(): bool
    {
        return app(self::class)->suppressDepth > 0;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function dispatch(string $type, array $data = []): void
    {
        if (self::suppressed()) {
            return;
        }

        $this->queueSignedWebhook($type, $data);
        $this->notifierFanout->dispatch($type, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function queueSignedWebhook(string $type, array $data): void
    {
        $url = $this->projectSettings->integrations()->webhookUrl();
        if ($url === null) {
            return;
        }

        if ($this->endpoints->configured()?->isDisabled) {
            $this->deliveryLog->recordSkipped('evt_'.Str::lower((string) Str::ulid()), $type, OutboundWebhookDeliveryLogService::PAUSED_MESSAGE, 0);

            return;
        }

        // Prefer refuse over empty-key HMAC (deterministic, false authenticity).
        if ($this->projectSettings->integrations()->webhookSecret() === null) {
            Log::warning('Outbound webhook refused: URL configured without signing secret', [
                'type' => $type,
            ]);

            return;
        }

        // Forward-compat: still deliver, but flag drift from the frozen catalog.
        if (! OutboundWebhookCatalogService::has($type)) {
            Log::warning('Outbound webhook type missing from catalog', [
                'type' => $type,
            ]);
        }

        $pending = DeliverOutboundWebhookJob::dispatch(
            'evt_'.Str::lower((string) Str::ulid()),
            $type,
            now()->utc()->format('Y-m-d\TH:i:s\Z'),
            $data,
        );

        // RefreshDatabase wraps tests in a transaction; afterCommit never fires there.
        if (! app()->runningUnitTests()) {
            $pending->afterCommit();
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function dispatchItem(string $type, CollectionItem $item, ?Collection $collection = null, array $extra = []): void
    {
        $collection ??= $item->relationLoaded('collection')
            ? $item->collection
            : $item->collection()->first();

        $this->dispatch($type, [
            'collection_id' => $item->collection_id,
            'collection_slug' => $collection?->slug,
            'item_id' => $item->id,
            ...$extra,
        ]);
    }

    public function dispatchCollection(string $type, Collection $collection): void
    {
        $this->dispatch($type, [
            'collection_id' => $collection->id,
            'collection_slug' => $collection->slug,
        ]);
    }

    public function dispatchFile(string $type, File $file): void
    {
        $this->dispatch($type, [
            'file_id' => $file->id,
        ]);
    }

    public function dispatchPing(): void
    {
        $this->dispatch('ping', []);
    }
}
