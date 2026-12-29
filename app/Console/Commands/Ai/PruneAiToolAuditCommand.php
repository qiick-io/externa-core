<?php

declare(strict_types=1);

namespace App\Console\Commands\Ai;

use App\Enums\PendingToolCallStatusEnum;
use App\Models\PendingToolCall;
use App\Services\Ai\AiToolApprovalService;
use Illuminate\Console\Command;

/**
 * Expire overdue PendingToolCall rows and prune resolved ones. Their activity log entries follow the
 * activity log retention (Settings → General).
 */
class PruneAiToolAuditCommand extends Command
{
    /** Rows deleted per statement, so a large backlog never locks the table for long. */
    private const int DELETE_BATCH_SIZE = 1000;

    protected $signature = 'externa:prune-ai-tool-audit
                            {--dry-run : Count what would be expired and pruned without changing it}';

    /** The released name, kept until 2.0 so cron entries and scripts keep working. */
    protected $aliases = ['ai:prune-tool-audit'];

    protected $description = 'Expire overdue AI tool approvals and prune aged resolved ones';

    public function handle(AiToolApprovalService $approvals): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $expired = $approvals->expireOverdue(isDryRun: $isDryRun);

        $retentionDays = max(1, (int) config('ai.tools.audit_retention_days', 90));
        $cutoff = now()->subDays($retentionDays);

        $prunedPending = 0;
        $resolved = PendingToolCall::query()
            ->select('id')
            ->whereIn('status', [
                PendingToolCallStatusEnum::Rejected,
                PendingToolCallStatusEnum::Expired,
                PendingToolCallStatusEnum::Executed,
                PendingToolCallStatusEnum::Failed,
            ])
            ->where('updated_at', '<', $cutoff);

        if ($isDryRun) {
            $this->info(sprintf(
                '%d pending approval(s) would expire; %d resolved pending_tool_calls older than %d day(s) would be pruned.',
                $expired,
                $resolved->count(),
                $retentionDays,
            ));

            return self::SUCCESS;
        }

        $resolved->chunkById(self::DELETE_BATCH_SIZE, function ($calls) use (&$prunedPending): void {
            $prunedPending += PendingToolCall::query()->whereKey($calls->modelKeys())->delete();
        });

        $this->info(sprintf(
            'Expired %d pending approval(s); pruned %d resolved pending_tool_calls older than %d day(s).',
            $expired,
            $prunedPending,
            $retentionDays,
        ));

        return self::SUCCESS;
    }
}
