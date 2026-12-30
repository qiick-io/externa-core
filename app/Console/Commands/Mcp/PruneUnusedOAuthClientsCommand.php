<?php

declare(strict_types=1);

namespace App\Console\Commands\Mcp;

use App\Models\ApiKey;
use App\Services\Mcp\McpOAuthServerService;
use Illuminate\Console\Command;
use Laravel\Passport\Client;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Delete MCP OAuth clients that never completed an authorisation and are older than the
 * configured retention (default 24 hours) (#815).
 *
 * A successful authorisation is any `api_keys` row with that `oauth_client_id` (including a
 * later-revoked grant). Clients that only registered themselves and never received consent
 * are removed so open DCR cannot fill the clients table forever.
 */
#[AsCommand(name: 'externa:prune-unused-oauth-clients|mcp:prune-unused-oauth-clients')]
class PruneUnusedOAuthClientsCommand extends Command
{
    protected $signature = 'externa:prune-unused-oauth-clients
                            {--dry-run : List clients that would be deleted without deleting them}';

    /** The released name, kept until 2.0 so cron entries and scripts keep working. */
    protected $aliases = ['mcp:prune-unused-oauth-clients'];

    protected $description = 'Delete unused MCP OAuth clients with no successful authorisation';

    /** Clients deleted per statement, so open DCR cannot build a backlog that locks the table. */
    private const int DELETE_BATCH_SIZE = 1000;

    public function handle(McpOAuthServerService $oauthServer): int
    {
        $retentionHours = $oauthServer->unusedClientRetentionHours();
        $cutoff = now()->subHours($retentionHours);
        // A correlated anti-join (F9, never NOT IN), run again by every statement: a client
        // authorised while the run is going is never deleted.
        $unused = fn () => Client::query()
            ->where('created_at', '<', $cutoff)
            ->whereNotExists(fn ($grants) => $grants->selectRaw('1')
                ->from((new ApiKey)->getTable())
                ->whereColumn('oauth_client_id', (new Client)->getTable().'.id'));
        $query = $unused();

        $count = (clone $query)->count();

        if ($this->option('dry-run')) {
            $this->info(sprintf(
                '%d unused OAuth client(s) older than %d hour(s) would be deleted.',
                $count,
                $retentionHours,
            ));

            return self::SUCCESS;
        }

        $deleted = 0;

        $query->select('id')->chunkById(self::DELETE_BATCH_SIZE, function ($clients) use ($unused, &$deleted): void {
            $deleted += $unused()->whereKey($clients->modelKeys())->delete();
        });

        $this->info(sprintf('Deleted %d unused OAuth client(s).', $deleted));

        return self::SUCCESS;
    }
}
