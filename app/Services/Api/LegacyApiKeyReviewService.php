<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Services\Settings\SettingsRepositoryService;

/** Stores the instance operator's acknowledgement that legacy key ownership was reviewed. */
final readonly class LegacyApiKeyReviewService
{
    // Same setting as Externa 1.6, so a review completed on 1.5.x stays complete after the upgrade.
    private const string GROUP = 'api-key-ownership';

    private const string KEY = 'legacy-review-completed';

    public function __construct(private SettingsRepositoryService $settings) {}

    public function isComplete(): bool
    {
        return $this->settings->get(SettingsRepositoryService::SCOPE_PROJECT, self::GROUP, self::KEY) === true;
    }

    /** The caller records the decision in the same transaction. */
    public function complete(): void
    {
        $this->settings->set(SettingsRepositoryService::SCOPE_PROJECT, self::GROUP, self::KEY, true);
    }
}
