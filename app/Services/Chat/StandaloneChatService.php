<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Services\Settings\SettingsRepositoryService;

/**
 * Whether standalone direct and group chats (the /chat hub) are on for this install.
 *
 * Deprecated in 1.6 and removed in 2.0. When off, the hub leaves the navigation and nobody can
 * start a direct chat or add people to one; existing chats stay readable and exportable. The
 * `externa.chat.standalone` config value wins when set; otherwise the `chat.standalone` project
 * setting decides, which the 1.6 migration writes as true on installs that already had users,
 * so a fresh install starts with the feature off.
 */
class StandaloneChatService
{
    public const SETTINGS_GROUP = 'chat';

    public const SETTINGS_KEY = 'standalone';

    public function __construct(
        private SettingsRepositoryService $settings,
    ) {}

    public function isEnabled(): bool
    {
        $configuredValue = config('externa.chat.standalone');

        if ($configuredValue !== null && $configuredValue !== '') {
            return filter_var($configuredValue, FILTER_VALIDATE_BOOLEAN);
        }

        return once(fn (): bool => (bool) $this->settings->get(
            SettingsRepositoryService::SCOPE_PROJECT,
            self::SETTINGS_GROUP,
            self::SETTINGS_KEY,
            default: false,
        ));
    }
}
