<?php

declare(strict_types=1);

namespace App\Actions\Mcp;

use App\Models\User;
use App\Services\Mcp\McpOAuthSettingsService;
use Illuminate\Support\Facades\DB;

/** Stores the admission setting and its audit entry together. Existing grants are retained. */
final readonly class UpdateMcpOAuthSettingAction
{
    public function __construct(private McpOAuthSettingsService $settings) {}

    public function execute(User $actor, bool $isEnabled): void
    {
        DB::transaction(function () use ($actor, $isEnabled): void {
            $this->settings->persist($isEnabled);

            $event = $isEnabled ? 'mcp_oauth_enabled' : 'mcp_oauth_disabled';
            activity('mcp-oauth')->causedBy($actor)->event($event)->log($event);
        });
    }
}
