<?php

declare(strict_types=1);

/**
 * Console commands and scheduled maintenance tasks.
 *
 * Schedules purge the activity log, clean up stale uploads/zips, AI attachments, sync sources,
 * and collection item revisions past retention limits, and warn about expiring API keys.
 */

use App\Actions\PruneActivityLogAction;
use App\Console\Commands\Ai\PruneAiToolAuditCommand;
use App\Console\Commands\Mcp\PruneUnusedOAuthClientsCommand;
use App\Console\Commands\PruneCollectionItemRevisionsCommand;
use App\Models\FactorConfirmation;
use App\Services\Authorization\ResourceGrantRollbackService;
use App\Services\InstanceHealthService;
use App\Services\Users\UserErasureService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::when(static fn (): bool => ! app(ResourceGrantRollbackService::class)->requiresIntersection())->group(function (): void {
    // The purge of laravel-audit with the policy of Settings → General. Scheduled here, with the package's
    // own schedule off (config/audit.php), to record the result of each run. The package bounds each run
    // (20,000 rows and 30 seconds), ActivityPurgeLimitService stops a blocked one, and the next one continues.
    // The overlap lock expires after 10 minutes, well past the longest run, in case a run is killed.
    Schedule::call(fn () => app(PruneActivityLogAction::class)->execute())
        ->name('activity:prune')->dailyAt('03:00')->timezone('UTC')->withoutOverlapping(10)->onOneServer();
    Schedule::call(fn () => app(UserErasureService::class)->resumeHeld())
        ->name('erasure:resume-held')->daily()->withoutOverlapping()->onOneServer();
    Schedule::command('externa:cleanup-stale-file-uploads')->hourly();
    Schedule::command('externa:cleanup-expired-file-zips')->hourly();
    Schedule::command('externa:cleanup-ai-chat-attachments')->daily();
    Schedule::command(PruneAiToolAuditCommand::class)->daily()->withoutOverlapping()->onOneServer();
    // Hourly: orphans live at most TTL + 1h instead of TTL + 24h (chat attachments fill the local disk).
    Schedule::command('externa:cleanup-chat-attachments')->hourly();
    Schedule::command('externa:run-ai-sync-sources')->everyMinute()->withoutOverlapping()->onOneServer();
    Schedule::command('externa:process-collection-item-schedules')->everyMinute()->withoutOverlapping()->onOneServer();
    Schedule::command(PruneCollectionItemRevisionsCommand::class)->daily()->withoutOverlapping()->onOneServer();
    Schedule::command('externa:notify-expiring-api-keys')->daily()->onOneServer();
    Schedule::command(PruneUnusedOAuthClientsCommand::class)->hourly()->withoutOverlapping()->onOneServer();
    // Revoked and long-expired OAuth rows; keeps refresh lineage until it expires (PurgeMcpOAuthTokensCommand).
    Schedule::command('passport:purge')->daily()->onOneServer()->withoutOverlapping();
    // Factor confirmations live five minutes; expired and spent rows are kept for nothing.
    Schedule::call(fn () => FactorConfirmation::query()->where('expires_at', '<=', now())->delete())
        ->name('factor-confirmations:prune')->hourly()->onOneServer();
});

Schedule::call(fn () => InstanceHealthService::recordSchedulerHeartbeat())->everyMinute()->name('instance-health:scheduler-heartbeat');
