<?php

declare(strict_types=1);

namespace App\Ai\Storage;

use App\Services\Ai\AiToolArgumentAllowlistService;
use Illuminate\Support\Collection;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Override;

/**
 * Applies AiToolArgumentAllowlistService before a tool call is stored and whenever a stored
 * turn is read back (model replay, approval resume, rewrites), so an argument the tool does
 * not declare, such as a password, is never stored or replayed from history, and a declared
 * credential is stored only as a redacted or sealed value (AiSensitiveToolArgumentService).
 * Rows written by earlier releases are cleaned the same way as they are read, and at rest by
 * `ai:scrub-tool-call-arguments`.
 */
class AllowlistedConversationStore extends DatabaseConversationStore
{
    #[Override]
    public function storeApprovalResults(string $conversationId, array $toolResults): void
    {
        $allowlist = app(AiToolArgumentAllowlistService::class);

        foreach ($toolResults as $toolResult) {
            $toolResult->arguments = $allowlist->displayed($toolResult->name, $toolResult->arguments);
        }

        parent::storeApprovalResults($conversationId, $toolResults);
    }

    /** @return Collection<int, array{content: string, tool_calls: array<mixed>, reasoning: string, replay_blocks: array<mixed>, provider_tool_calls: array<mixed>}> */
    #[Override]
    protected function stepsFor(AgentPrompt $prompt, AgentResponse $response): Collection
    {
        return parent::stepsFor($prompt, $response)->map(fn (array $step): array => $this->allowlistedStep($step, isStoring: true));
    }

    /** @return Collection<int, array{content: string, tool_calls: array<mixed>, reasoning: string, replay_blocks: array<mixed>, provider_tool_calls: array<mixed>}> */
    #[Override]
    protected function decodedSteps(object $record): Collection
    {
        return parent::decodedSteps($record)->map(fn (array $step): array => $this->allowlistedStep($step, isStoring: false));
    }

    /**
     * @param  array{content: string, tool_calls: array<mixed>, reasoning: string, replay_blocks: array<mixed>, provider_tool_calls: array<mixed>}  $step
     * @return array{content: string, tool_calls: array<mixed>, reasoning: string, replay_blocks: array<mixed>, provider_tool_calls: array<mixed>}
     */
    private function allowlistedStep(array $step, bool $isStoring): array
    {
        $toolCalls = app(AiToolArgumentAllowlistService::class)->toolCalls($step['tool_calls'], $isStoring);

        return $toolCalls === $step['tool_calls'] ? $step : [...$step, 'tool_calls' => $toolCalls, 'replay_blocks' => []];
    }
}
