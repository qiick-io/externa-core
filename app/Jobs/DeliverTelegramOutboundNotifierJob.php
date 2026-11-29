<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Settings\ProjectSettingsService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * POST sendMessage to the Telegram Bot API for a configured chat.
 */
class DeliverTelegramOutboundNotifierJob implements ShouldQueue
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
        $token = $projectSettings->integrations()->notifierTelegramBotToken();
        $chatId = $projectSettings->integrations()->notifierTelegramChatId();
        if ($token === null || $chatId === null) {
            return;
        }

        $endpoint = 'https://api.telegram.org/bot'.$token.'/sendMessage';

        // Host is fixed to api.telegram.org (not user-configured); still refuse redirects.
        // The endpoint URL carries the secret, and connection errors quote it: never let it reach logs or failed_jobs.
        try {
            $response = Http::timeout(5)
                ->connectTimeout(3)
                ->withoutRedirecting()
                ->withHeaders(['User-Agent' => 'Externa-Notifiers/1.0'])
                ->post($endpoint, [
                    'chat_id' => $chatId,
                    'text' => $this->message,
                    'parse_mode' => 'HTML',
                    'disable_web_page_preview' => true,
                ]);
        } catch (ConnectionException) {
            throw new RuntimeException(sprintf('Telegram notifier delivery failed (%s): connection error', $this->type));
        }

        if (! $response->successful()) {
            $description = $response->json('description');
            $detail = is_string($description) && $description !== ''
                ? ' — '.$description
                : '';

            throw new RuntimeException(sprintf(
                'Telegram notifier delivery failed (%s): HTTP %s%s',
                $this->type,
                $response->status(),
                $detail,
            ));
        }
    }

    public function failed(?Throwable $exception): void
    {
        // Log the class only: a message from an unexpected exception may still quote the secret endpoint.
        Log::warning('Telegram notifier delivery exhausted retries', [
            'type' => $this->type,
            'exception' => $exception !== null ? $exception::class : null,
        ]);
    }
}
