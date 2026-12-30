<?php

declare(strict_types=1);

namespace App\Actions;

use App\Services\Settings\ProjectSettingsService;
use App\Services\Settings\SettingsRepositoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Saves the current and overlapping webhook credentials atomically with the integration settings. */
class UpdateProjectIntegrationsAction
{
    private const int ROTATION_GRACE_HOURS = 24;

    public function __construct(
        private readonly SettingsRepositoryService $settings,
        private readonly ProjectSettingsService $projectSettings,
    ) {}

    /** @param array<string, mixed> $values */
    public function execute(array $values): void
    {
        DB::transaction(function () use ($values): void {
            $stored = $this->settings->project('project', shouldLock: true);
            $storedUrl = $stored['webhook_url'] ?? null;
            $storedUrl = is_string($storedUrl) && trim($storedUrl) !== '' ? trim($storedUrl) : null;
            $url = array_key_exists('webhook_url', $values) ? $values['webhook_url'] : $storedUrl;
            $hasUrlChanged = $url !== $storedUrl;
            $previous = $hasUrlChanged ? null : ($stored['webhook_previous_secret'] ?? null);
            $currentCiphertext = $stored['webhook_secret'] ?? null;
            $newCiphertext = $values['webhook_secret'] ?? null;
            $newSecret = $this->projectSettings->decryptSecret($newCiphertext);
            $currentSecret = $this->projectSettings->decryptSecret($currentCiphertext);
            $hasSecretChanged = $newSecret !== null && $newSecret !== $currentSecret;

            if (! is_array($previous) || ! is_int($previous['expires_at'] ?? null) || $previous['expires_at'] <= now()->getTimestamp()) {
                $previous = null;
            }

            if ($newSecret !== null && $newSecret === $currentSecret) {
                unset($values['webhook_secret']);
            } elseif (! $hasUrlChanged && $url !== null && is_string($currentCiphertext) && $currentSecret !== null && is_string($newCiphertext) && $hasSecretChanged) {
                $previous = [
                    'ciphertext' => $currentCiphertext,
                    'active_digest' => hash('sha256', $newCiphertext),
                    'expires_at' => now()->addHours(self::ROTATION_GRACE_HOURS)->getTimestamp(),
                    'url' => $url,
                ];
            }

            if ($previous !== ($stored['webhook_previous_secret'] ?? null)) {
                $values['webhook_previous_secret'] = $previous;
            }

            if ($hasUrlChanged || $hasSecretChanged || $this->haveEventsChanged($stored, $values)) {
                $values['webhook_generation'] = (string) Str::uuid();
                $values['webhook_disabled_revision'] = null;
                $values['webhook_failure_streak'] = null;
            }

            $this->settings->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', $values);
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $stored
     * @param  array<string, mixed>  $values
     */
    private function haveEventsChanged(array $stored, array $values): bool
    {
        if (! array_key_exists('notifier_event_types', $values)) {
            return false;
        }

        $integrations = $this->projectSettings->integrations();
        $previous = $integrations->normalize($stored)['notifier_event_types'];
        $selected = $integrations->normalize($values)['notifier_event_types'];
        sort($previous);
        sort($selected);

        return $previous !== $selected;
    }
}
