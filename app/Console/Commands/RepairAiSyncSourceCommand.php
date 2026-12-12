<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ai\Support\SafeRemoteUrlValidator;
use App\Models\AiSyncSource;
use App\Services\Ai\AiToolArgumentAllowlistService;
use Illuminate\Console\Command;

/**
 * Lists the sync sources `ai:run-sync-sources` skips because their URL holds credentials, and
 * repairs one. The token is read with a hidden prompt, so it never reaches shell arguments,
 * shell or PsySH history, or logs; it is stored in the encrypted `auth_bearer` column.
 */
class RepairAiSyncSourceCommand extends Command
{
    protected $signature = 'ai:repair-sync-source {source? : ID of the blocked source to repair; omit to list them}';

    protected $description = 'List AI sync sources whose URL contains credentials, or give one a clean URL and an encrypted token';

    public function handle(AiToolArgumentAllowlistService $allowlist): int
    {
        $id = $this->argument('source');

        if ($id === null) {
            $blocked = AiSyncSource::query()->orderBy('id')->get()
                ->filter(fn (AiSyncSource $source): bool => $allowlist->hasCredentials((string) $source->url));

            if ($blocked->isEmpty()) {
                $this->info('No sync source has credentials in its URL.');

                return self::SUCCESS;
            }

            // Never the URL itself: it holds the credential.
            $this->table(['ID', 'User', 'Collection', 'Enabled', 'Last status'], $blocked->map(fn (AiSyncSource $source): array => [
                $source->id, $source->user_id, $source->collection_id, $source->enabled ? 'yes' : 'no', $source->last_status,
            ])->all());

            return self::SUCCESS;
        }

        $source = AiSyncSource::query()->find((int) $id);

        if ($source === null) {
            $this->error("Sync source #{$id} not found.");

            return self::FAILURE;
        }

        $url = trim((string) $this->ask('Public URL without credentials'));

        if ($allowlist->hasCredentials($url) || ($error = SafeRemoteUrlValidator::validate($url)) !== null) {
            $this->error('The URL must be a public URL without user:password@ and without a token or key parameter.'.(isset($error) ? ' '.$error : ''));

            return self::FAILURE;
        }

        $token = trim((string) $this->secret('Bearer token (input is hidden; leave empty for none)'));

        $source->update(['url' => $url, 'auth_bearer' => $token !== '' ? $token : null, 'last_status' => null]);

        activity()
            ->useLog('ai')
            ->event('ai_sync_source_repaired')
            ->performedOn($source)
            ->withProperties(['source_id' => $source->id, 'has_token' => $token !== ''])
            ->log('AI sync source URL replaced from the console');

        $this->info("Sync source #{$source->id} repaired; it runs at its next schedule.");

        return self::SUCCESS;
    }
}
