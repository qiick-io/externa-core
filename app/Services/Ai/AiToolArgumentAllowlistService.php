<?php

declare(strict_types=1);

namespace App\Services\Ai;

use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Streaming\Events\StreamEvent;
use Laravel\Ai\Streaming\Events\ToolApprovalRequest;
use Laravel\Ai\Streaming\Events\ToolCall;
use Laravel\Ai\Streaming\Events\ToolInputDelta;
use Laravel\Ai\Streaming\Events\ToolInputError;

/**
 * Keeps only the arguments a tool's schema declares. A key the model invents, such as a
 * password, is dropped wherever a tool call is stored, replayed or streamed to the browser,
 * and the call is marked so that LogsAiToolUseTrait refuses it if an approval resumes it.
 */
class AiToolArgumentAllowlistService
{
    /**
     * Names (never values) of removed arguments. The key is undeclared too, so a stored call
     * that lost an argument is refused when an approval resumes it instead of running without it.
     */
    public const REMOVED_ARGUMENTS_KEY = 'undeclared_arguments_removed';

    /** @var array<string, array<string, true>> declared argument names by tool name */
    private array $declared = [];

    public function __construct(
        private readonly AiToolRegistryService $registry,
        private readonly AiSensitiveToolArgumentService $sensitive,
    ) {}

    /**
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    public function arguments(string $tool, array $arguments): array
    {
        if (! isset($this->declared[$tool])) {
            $properties = $this->registry->get($tool)?->inputSchema()['properties'] ?? [];
            $this->declared[$tool] = array_fill_keys(array_map('strval', array_keys((array) $properties)), true);
        }

        $kept = $this->declared[$tool] + [self::REMOVED_ARGUMENTS_KEY => true];
        $allowlisted = array_intersect_key($arguments, $kept);
        $removed = array_keys(array_diff_key($arguments, $kept));

        if ($removed !== []) {
            $previous = is_array($allowlisted[self::REMOVED_ARGUMENTS_KEY] ?? null) ? $allowlisted[self::REMOVED_ARGUMENTS_KEY] : [];
            $allowlisted[self::REMOVED_ARGUMENTS_KEY] = array_values(array_unique([...$previous, ...$removed]));
        }

        return $allowlisted;
    }

    /**
     * The tool calls of one stored step: declared arguments only, and no credential value. When
     * $isStoring, a call that waits for approval gets its credentials sealed until the approval
     * expires and every other call gets them redacted; when reading, a sealed reference of a
     * waiting call stays and everything else is redacted. When this changes the calls, the caller
     * must also empty the step's `replay_blocks`: those raw provider blocks still carry the
     * removed values, and without them the SDK rebuilds the turn from the calls.
     *
     * @param  array<mixed>  $toolCalls
     * @return array<mixed>
     */
    public function toolCalls(array $toolCalls, bool $isStoring = false): array
    {
        return array_map(function (mixed $toolCall) use ($isStoring): mixed {
            if (! is_array($toolCall) || ! is_array($toolCall['arguments'] ?? null)) {
                return $toolCall;
            }

            $tool = (string) ($toolCall['name'] ?? '');
            $arguments = $this->arguments($tool, $toolCall['arguments']);
            $isAwaitingApproval = PendingApproval::isPending($toolCall) && ($toolCall['denied'] ?? false) !== true;

            $arguments = $isStoring && $isAwaitingApproval
                ? $this->sensitive->seal($tool, $arguments, now()->addMinutes(max(1, (int) config('ai.tools.approval_ttl_minutes', 15))))
                : $this->sensitive->redact($tool, $arguments, isKeepingSealed: $isAwaitingApproval);

            return [...$toolCall, 'arguments' => $arguments];
        }, $toolCalls);
    }

    /**
     * Arguments as they may leave the server: declared only, credentials redacted.
     *
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    public function displayed(string $tool, array $arguments): array
    {
        return $this->sensitive->redact($tool, $this->arguments($tool, $arguments), isKeepingSealed: false);
    }

    /**
     * The SSE data line the requester receives for a stream event, or null to send nothing.
     * Built from a copy: the SDK still runs and stores the original event.
     */
    public function streamPayload(StreamEvent $event): ?string
    {
        return match (true) {
            $event instanceof ToolCall => (string) json_encode([
                ...$event->toArray(),
                'arguments' => $this->displayed($event->toolCall->name, $event->toolCall->arguments),
            ]),
            $event instanceof ToolApprovalRequest => (string) json_encode([
                ...$event->toArray(),
                'approvals' => $event->pendingApprovals->values()->map(fn (PendingApproval $approval): array => [
                    ...$approval->toArray(),
                    'arguments' => $this->displayed($approval->tool, $approval->arguments),
                ])->all(),
            ]),
            // Argument JSON as the model types it cannot be allowlisted; the chat UI does not read it.
            $event instanceof ToolInputDelta => null,
            $event instanceof ToolInputError => (string) json_encode([...$event->toArray(), 'input' => '']),
            default => (string) $event,
        };
    }
}
