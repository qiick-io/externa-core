<?php

declare(strict_types=1);

namespace App\Ai\Storage;

use App\Services\Ai\AiToolRegistryService;
use Illuminate\Support\Collection;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Override;

/**
 * Keeps only the arguments a tool's schema declares, before a tool call is stored and
 * whenever a stored turn is read back (model replay, approval resume, rewrites). A key
 * the model invents, such as a password, is never stored or replayed from history, and
 * the call is marked so that LogsAiToolUseTrait refuses it if an approval resumes it.
 * Rows written by earlier releases are cleaned the same way as they are read.
 */
class AllowlistedConversationStore extends DatabaseConversationStore
{
    /**
     * Names (never values) of removed arguments. The key is undeclared too, so a stored call
     * that lost an argument is refused when an approval resumes it instead of running without it.
     */
    public const REMOVED_ARGUMENTS_KEY = 'undeclared_arguments_removed';

    /** @var array<string, array<string, true>> declared argument names by tool name */
    private array $declared = [];

    #[Override]
    public function storeApprovalResults(string $conversationId, array $toolResults): void
    {
        foreach ($toolResults as $toolResult) {
            $toolResult->arguments = $this->allowlisted($toolResult->name, $toolResult->arguments);
        }

        parent::storeApprovalResults($conversationId, $toolResults);
    }

    /** @return Collection<int, array{content: string, tool_calls: array<mixed>, reasoning: string, replay_blocks: array<mixed>, provider_tool_calls: array<mixed>}> */
    #[Override]
    protected function stepsFor(AgentPrompt $prompt, AgentResponse $response): Collection
    {
        return parent::stepsFor($prompt, $response)->map($this->allowlistedStep(...));
    }

    /** @return Collection<int, array{content: string, tool_calls: array<mixed>, reasoning: string, replay_blocks: array<mixed>, provider_tool_calls: array<mixed>}> */
    #[Override]
    protected function decodedSteps(object $record): Collection
    {
        return parent::decodedSteps($record)->map($this->allowlistedStep(...));
    }

    /**
     * @param  array{content: string, tool_calls: array<mixed>, reasoning: string, replay_blocks: array<mixed>, provider_tool_calls: array<mixed>}  $step
     * @return array{content: string, tool_calls: array<mixed>, reasoning: string, replay_blocks: array<mixed>, provider_tool_calls: array<mixed>}
     */
    private function allowlistedStep(array $step): array
    {
        $toolCalls = array_map(fn (mixed $toolCall): mixed => is_array($toolCall) && is_array($toolCall['arguments'] ?? null)
            ? [...$toolCall, 'arguments' => $this->allowlisted((string) ($toolCall['name'] ?? ''), $toolCall['arguments'])]
            : $toolCall, $step['tool_calls']);

        if ($toolCalls !== $step['tool_calls']) {
            // Raw provider blocks still carry the dropped keys; without them the SDK rebuilds the turn from the calls.
            $step['replay_blocks'] = [];
            $step['tool_calls'] = $toolCalls;
        }

        return $step;
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    private function allowlisted(string $tool, array $arguments): array
    {
        if (! isset($this->declared[$tool])) {
            $properties = app(AiToolRegistryService::class)->get($tool)?->inputSchema()['properties'] ?? [];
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
}
