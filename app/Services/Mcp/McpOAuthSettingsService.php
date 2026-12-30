<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Services\Settings\SettingsRepositoryService;

/** Reads the OAuth admission decision from the primary on each request. */
final readonly class McpOAuthSettingsService
{
    private const string GROUP = 'mcp';

    private const string KEY = 'oauth_enabled';

    public function __construct(private SettingsRepositoryService $settings) {}

    public function isEnabled(): bool
    {
        return $this->settings->get(SettingsRepositoryService::SCOPE_PROJECT, self::GROUP, self::KEY, default: true, isPrimaryRead: true) === true;
    }

    public function persist(bool $isEnabled): void
    {
        $this->settings->set(SettingsRepositoryService::SCOPE_PROJECT, self::GROUP, self::KEY, $isEnabled);
    }
}
