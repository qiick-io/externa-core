<?php

declare(strict_types=1);

namespace App\Listeners\Ai;

use App\Ai\Support\AiActivityLogger;
use App\Models\User;
use App\Services\Ai\AiChatApprovalArgumentsService;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Events\ToolApprovalRequested;
use Laravel\Ai\Events\ToolApprovalResolved;
use Laravel\Ai\Responses\Data\ToolResult;

/**
 * Audit chat-surface tool approval requests and resolutions, and keep the full URL arguments
 * of a paused call for its approval (AiChatApprovalArgumentsService).
 */
class LogAiToolApprovalEventsListener
{
    public function handleRequested(ToolApprovalRequested $event): void
    {
        $actor = $event->conversationUser instanceof User ? $event->conversationUser : null;

        if ($actor !== null && $event->conversationId !== null) {
            // The steps keep only the cut copy; the approved calls of this pause run with these.
            app(AiChatApprovalArgumentsService::class)->rememberPause(
                $actor->id,
                $event->conversationId,
                $event->pendingApprovals->filter(fn (mixed $pending): bool => $pending instanceof PendingApproval),
            );
        }

        foreach ($event->pendingApprovals as $pending) {
            if (! $pending instanceof PendingApproval) {
                continue;
            }

            AiActivityLogger::toolDecision(
                actor: $actor,
                tool: $pending->tool,
                arguments: $pending->arguments,
                decision: 'pending',
                status: 'pending_approval',
                surface: 'chat',
                conversationId: $event->conversationId,
                extra: [
                    'approval_id' => $pending->id,
                    'reason' => $pending->reason,
                ],
            );
        }
    }

    public function handleResolved(ToolApprovalResolved $event): void
    {
        $actor = $event->conversationUser instanceof User ? $event->conversationUser : null;

        // The pause this resume was accepted for, not whichever pause is current by now.
        $pauseId = request()->attributes->get(AiChatApprovalArgumentsService::PAUSE_ATTRIBUTE);

        foreach ($event->toolResults as $result) {
            if (! $result instanceof ToolResult) {
                continue;
            }

            if ($actor !== null && $event->conversationId !== null && is_string($pauseId)) {
                // Already taken if the call ran; a denied call's arguments go here.
                app(AiChatApprovalArgumentsService::class)->forget($actor->id, $event->conversationId, $pauseId, $result->id);
            }

            $decision = $result->denied ? 'rejected' : 'approved';
            $status = $result->denied ? 'denied' : ($result->failed ? 'failed' : 'ok');

            AiActivityLogger::toolDecision(
                actor: $actor,
                tool: $result->name,
                arguments: $result->arguments,
                decision: $decision,
                status: $status,
                surface: 'chat',
                approver: $actor,
                result: is_string($result->result) ? $result->result : null,
                conversationId: $event->conversationId,
                extra: [
                    'approval_id' => $result->id,
                ],
            );
        }
    }
}
