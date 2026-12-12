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
     * Set to `true` on a call that lost an argument. The key is undeclared too, so such a stored
     * call is refused when an approval resumes it instead of running without the argument. It
     * holds no names or values: a model-supplied key or value never survives under it.
     */
    public const REMOVED_ARGUMENTS_KEY = 'undeclared_arguments_removed';

    /** @var array<string, array<string, true>> declared argument names by tool name */
    private array $declared = [];

    public function __construct(private readonly AiToolRegistryService $registry) {}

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

        $allowlisted = array_intersect_key($arguments, $this->declared[$tool]);

        // Any undeclared key, an earlier marker included, leaves only a fixed marker behind.
        if ($allowlisted !== $arguments) {
            $allowlisted[self::REMOVED_ARGUMENTS_KEY] = true;
        }

        return $allowlisted;
    }

    /**
     * Arguments as the chat shows them: declared only, with credential-named values redacted.
     *
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    public function displayed(string $tool, array $arguments): array
    {
        return app(AiToolArgumentRedactorService::class)->redactCredentials($this->arguments($tool, $arguments));
    }

    /**
     * The tool calls of one stored step. When this changes them, the caller must also empty the
     * step's `replay_blocks`: those raw provider blocks still carry the dropped keys, and without
     * them the SDK rebuilds the turn from the calls.
     *
     * @param  array<mixed>  $toolCalls
     * @return array<mixed>
     */
    public function toolCalls(array $toolCalls): array
    {
        return array_map(fn (mixed $toolCall): mixed => is_array($toolCall) && is_array($toolCall['arguments'] ?? null)
            ? [...$toolCall, 'arguments' => $this->arguments((string) ($toolCall['name'] ?? ''), $toolCall['arguments'])]
            : $toolCall, $toolCalls);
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
