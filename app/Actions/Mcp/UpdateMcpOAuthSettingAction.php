<?php

declare(strict_types=1);

namespace App\Actions\Mcp;

use App\Models\User;
use App\Services\Mcp\McpOAuthServerService;
use App\Services\Mcp\McpOAuthSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Stores the admission setting and its audit entry together. Existing grants are retained. */
final readonly class UpdateMcpOAuthSettingAction
{
    public function __construct(
        private McpOAuthSettingsService $settings,
        private McpOAuthServerService $oauthServer,
    ) {}

    public function execute(User $actor, bool $isEnabled): void
    {
        if ($isEnabled && ! $this->oauthServer->hasValidIssuer()) {
            throw ValidationException::withMessages(['isEnabled' => McpOAuthServerService::ISSUER_REQUIREMENT]);
        }

        DB::transaction(function () use ($actor, $isEnabled): void {
            $this->settings->persist($isEnabled);

            $event = $isEnabled ? 'mcp_oauth_enabled' : 'mcp_oauth_disabled';
            activity('mcp-oauth')->causedBy($actor)->event($event)->log($event);
        });
    }
}
