<?php

namespace App\Console\Commands;

use App\Jobs\ImportCollectionJob;
use App\Models\AiSyncSource;
use App\Services\Ai\AiToolArgumentAllowlistService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('externa:run-ai-sync-sources', aliases: ['ai:run-sync-sources'])]
#[Description('Queue due AI remote collection sync sources')]
/**
 * Artisan command that runs configured AI sync sources on a schedule or demand.
 */
class RunAiSyncSourcesCommand extends Command
{
    /** `last_status` of a source whose URL holds credentials; it is not run until the URL is fixed. */
    public const CREDENTIAL_URL_STATUS = 'blocked: URL contains credentials';

    /**
     * Execute the command.
     */
    /**
     * Queue import jobs for sync sources that are due to run.
     */
    public function handle(): int
    {
        $queued = 0;

        AiSyncSource::query()
            ->where('enabled', true)
            ->eachById(function (AiSyncSource $source) use (&$queued): void {
                if (
                    $source->last_run_at !== null
                    && $source->last_run_at->addMinutes($source->interval_minutes)->isFuture()
                ) {
                    return;
                }

                // The import tool refuses URLs with credentials. Saying so on the source (and in the log,
                // by id) tells the operator which source to fix, instead of a generic job failure.
                if (app(AiToolArgumentAllowlistService::class)->hasCredentials((string) $source->url)) {
                    $source->update(['last_run_at' => now(), 'last_status' => self::CREDENTIAL_URL_STATUS]);
                    Log::warning('AI sync source skipped: its URL contains credentials', ['source_id' => $source->id]);
                    $this->warn("Sync source #{$source->id} skipped: its URL contains credentials. See UPGRADING.md.");

                    return;
                }

                $source->update([
                    'last_run_at' => now(),
                    'last_status' => 'queued',
                ]);

                dispatch(new ImportCollectionJob(
                    userId: $source->user_id,
                    conversationId: null,
                    sourceType: 'remote_json',
                    url: $source->url,
                    collectionId: $source->collection_id,
                    upsertKey: $source->upsert_key,
                    authBearer: $source->auth_bearer,
                    syncSourceId: $source->id,
                ));
                $queued++;
            });

        $this->info("Queued {$queued} sync source(s).");

        return self::SUCCESS;
    }
}
