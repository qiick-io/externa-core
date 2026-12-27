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

    protected $signature = 'ai:prune-tool-audit';

    protected $description = 'Expire overdue AI tool approvals and prune aged resolved ones';

    public function handle(AiToolApprovalService $approvals): int
    {
        $expired = $approvals->expireOverdue();

        $retentionDays = max(1, (int) config('ai.tools.audit_retention_days', 90));
        $cutoff = now()->subDays($retentionDays);

        $prunedPending = 0;

        PendingToolCall::query()
            ->select('id')
            ->whereIn('status', [
                PendingToolCallStatusEnum::Rejected,
                PendingToolCallStatusEnum::Expired,
                PendingToolCallStatusEnum::Executed,
                PendingToolCallStatusEnum::Failed,
            ])
            ->where('updated_at', '<', $cutoff)
            ->chunkById(self::DELETE_BATCH_SIZE, function ($calls) use (&$prunedPending): void {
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
