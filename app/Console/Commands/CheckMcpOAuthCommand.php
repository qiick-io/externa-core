<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Mcp\McpOAuthServerService;
use Illuminate\Console\Command;

/** Explains deployment conditions that keep Externa's native OAuth issuer unavailable. */
final class CheckMcpOAuthCommand extends Command
{
    protected $signature = 'externa:check-mcp-oauth';

    /** The released name, kept until 2.0 so cron entries and scripts keep working. */
    protected $aliases = ['mcp-oauth:check'];

    protected $description = 'Report whether MCP OAuth is on and ready';

    public function handle(McpOAuthServerService $oauthServer): int
    {
        $this->line('Issuer: '.$oauthServer->issuer());

        if (! $oauthServer->isConfiguredEnabled()) {
            $this->line('OAuth: off');

            return self::SUCCESS;
        }

        if (! $oauthServer->hasValidIssuer()) {
            $this->error(McpOAuthServerService::ISSUER_REQUIREMENT);

            return self::FAILURE;
        }

        if (! $oauthServer->hasPassportKeys()) {
            $this->error('OAuth is unavailable because Passport keys are missing.');

            return self::FAILURE;
        }

        $this->line('OAuth: ready');

        return self::SUCCESS;
    }
}
