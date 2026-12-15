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
            $url = $values['webhook_url'] ?? null;
            $storedUrl = $stored['webhook_url'] ?? null;
            $sameEndpoint = is_string($storedUrl) && $url === trim($storedUrl);
            $previous = $sameEndpoint ? ($stored['webhook_previous_secret'] ?? null) : null;
            $currentCiphertext = $stored['webhook_secret'] ?? null;
            $newCiphertext = $values['webhook_secret'] ?? null;
            $newSecret = $this->projectSettings->decryptSecret($newCiphertext);
            $currentSecret = $this->projectSettings->decryptSecret($currentCiphertext);

            if (! is_array($previous) || ! is_int($previous['expires_at'] ?? null) || $previous['expires_at'] <= now()->getTimestamp()) {
                $previous = null;
            }

            if ($newSecret !== null && $newSecret === $currentSecret) {
                unset($values['webhook_secret']);
            } elseif ($sameEndpoint && is_string($currentCiphertext) && $currentSecret !== null && is_string($newCiphertext) && $newSecret !== null) {
                $previous = [
                    'ciphertext' => $currentCiphertext,
                    'active_digest' => hash('sha256', $newCiphertext),
                    'expires_at' => now()->addHours(self::ROTATION_GRACE_HOURS)->getTimestamp(),
                    'url' => $url,
                ];
            }

            $this->settings->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
                ...$values,
                'webhook_previous_secret' => $previous,
                'webhook_generation' => (string) Str::uuid(),
                'webhook_disabled_revision' => null,
                'webhook_failure_streak' => null,
            ]);
        }, attempts: 3);
    }
}
