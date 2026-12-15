<?php

declare(strict_types=1);

namespace App\Services\Webhooks;

use App\Data\OutboundWebhookEndpointData;
use App\Enums\OutboundWebhookReceiverOutcomeEnum;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Reads the endpoint and applies a receiver's request to stop deliveries. */
class OutboundWebhookEndpointService
{
    private const int CONSECUTIVE_FAILURE_LIMIT = 10;

    private const int DAYS_WITHOUT_SUCCESS = 5;

    public function __construct(private readonly SettingsRepositoryService $settings) {}

    public function configured(): ?OutboundWebhookEndpointData
    {
        $stored = $this->settings->project('project');
        if ($this->hasExpiredPreviousSecret($stored)) {
            $stored = $this->clearExpiredPreviousSecret();
        }

        return $this->fromSettings($stored);
    }

    /**
     * Re-read under the same lock as rotation so a stale read cannot clear a fresh previous key.
     *
     * @return array<string, mixed>
     */
    private function clearExpiredPreviousSecret(): array
    {
        return DB::transaction(function (): array {
            $stored = $this->settings->project('project', shouldLock: true);
            if ($this->hasExpiredPreviousSecret($stored)) {
                $this->settings->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_previous_secret', null);
                $stored['webhook_previous_secret'] = null;
            }

            return $stored;
        }, attempts: 3);
    }

    /** @param array<string, mixed> $stored */
    private function hasExpiredPreviousSecret(array $stored): bool
    {
        $previous = $stored['webhook_previous_secret'] ?? null;

        return is_array($previous)
            && is_int($previous['expires_at'] ?? null)
            && $previous['expires_at'] <= now()->getTimestamp();
    }

    /** @param array<string, mixed> $stored */
    private function fromSettings(array $stored): ?OutboundWebhookEndpointData
    {
        $url = $stored['webhook_url'] ?? null;

        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $ciphertext = $stored['webhook_secret'] ?? null;
        $previous = $stored['webhook_previous_secret'] ?? null;
        $generation = $stored['webhook_generation'] ?? null;
        $revision = hash('sha256', serialize([$url, $ciphertext, $generation]));

        $previousCiphertext = is_string($ciphertext)
            && is_array($previous)
            && ($previous['url'] ?? null) === trim($url)
            && ($previous['active_digest'] ?? null) === hash('sha256', $ciphertext)
            && is_int($previous['expires_at'] ?? null)
            && $previous['expires_at'] > now()->getTimestamp()
            && is_string($previous['ciphertext'] ?? null)
            ? $previous['ciphertext']
            : null;

        return new OutboundWebhookEndpointData(
            url: trim($url),
            revision: $revision,
            ciphertext: is_string($ciphertext) ? $ciphertext : null,
            previousCiphertext: $previousCiphertext,
            isDisabled: ($stored['webhook_disabled_revision'] ?? null) === $revision,
        );
    }

    /** An in-flight response cannot change the delivery state of a newly saved configuration. */
    public function recordReceiverOutcome(OutboundWebhookEndpointData $endpoint, int $status): OutboundWebhookReceiverOutcomeEnum
    {
        return DB::transaction(function () use ($endpoint, $status): OutboundWebhookReceiverOutcomeEnum {
            $stored = $this->settings->project('project', shouldLock: true);
            $current = $this->fromSettings($stored);

            if ($current === null || $current->revision !== $endpoint->revision || $current->isDisabled) {
                return OutboundWebhookReceiverOutcomeEnum::Discarded;
            }

            $streak = $stored['webhook_failure_streak'] ?? null;
            if ($status >= Response::HTTP_OK && $status < Response::HTTP_MULTIPLE_CHOICES) {
                if ($streak !== null) {
                    $this->settings->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_failure_streak', null);
                }

                return OutboundWebhookReceiverOutcomeEnum::Recorded;
            }

            $now = now();
            $matchesRevision = is_array($streak) && ($streak['revision'] ?? null) === $endpoint->revision;
            $count = $matchesRevision && is_int($streak['count'] ?? null) ? $streak['count'] + 1 : 1;
            $since = $matchesRevision && is_int($streak['since'] ?? null) ? $streak['since'] : $now->getTimestamp();

            if ($status === Response::HTTP_GONE
                || ($count >= self::CONSECUTIVE_FAILURE_LIMIT && $since <= $now->subDays(self::DAYS_WITHOUT_SUCCESS)->getTimestamp())) {
                $this->settings->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_disabled_revision', $endpoint->revision);

                return OutboundWebhookReceiverOutcomeEnum::Paused;
            }

            $this->settings->set(SettingsRepositoryService::SCOPE_PROJECT, 'project', 'webhook_failure_streak', [
                'revision' => $endpoint->revision,
                'count' => $count,
                'since' => $since,
            ]);

            return OutboundWebhookReceiverOutcomeEnum::Recorded;
        }, attempts: 3);
    }
}
