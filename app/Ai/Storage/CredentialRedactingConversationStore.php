<?php

declare(strict_types=1);

namespace App\Ai\Storage;

use App\Services\Ai\AiToolArgumentRedactorService;
use Illuminate\Support\Collection;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Storage\DatabaseConversationStore;
use Override;
use stdClass;
use Throwable;

/**
 * Keeps credentials out of stored AI conversations. A tool call's arguments are kept
 * as they are while the call waits for approval, because the approved run reads them
 * back; once the call is answered or denied, credential arguments are redacted.
 */
class CredentialRedactingConversationStore extends DatabaseConversationStore
{
    #[Override]
    public function storeAssistantMessage(string $conversationId, ?string $participantType, string|int|null $participantId, AgentPrompt $prompt, AgentResponse $response, ?Throwable $exception = null): ?string
    {
        $messageId = parent::storeAssistantMessage($conversationId, $participantType, $participantId, $prompt, $response, $exception);

        if ($messageId !== null) {
            $this->redactAnsweredCalls($this->table($this->messagesTable())->where('id', $messageId)->get());
        }

        return $messageId;
    }

    #[Override]
    public function storeApprovalResults(string $conversationId, array $toolResults): void
    {
        parent::storeApprovalResults($conversationId, $toolResults);

        $this->redactAnsweredCalls($this->assistantRows($conversationId)->where('status', MessageStatus::Paused)->get());
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     */
    private function redactAnsweredCalls(Collection $rows): void
    {
        $redactor = app(AiToolArgumentRedactorService::class);

        foreach ($rows as $row) {
            $steps = $this->decoded($row->steps);
            $redacted = array_map(function (mixed $step) use ($redactor): mixed {
                if (! is_array($step) || ! is_array($step['tool_calls'] ?? null)) {
                    return $step;
                }

                $step['tool_calls'] = array_map(fn (mixed $call): mixed => is_array($call)
                    && is_array($call['arguments'] ?? null)
                    && (array_key_exists('result', $call) || ($call['denied'] ?? false) === true)
                        ? [...$call, 'arguments' => $redactor->redactCredentials($call['arguments'])]
                        : $call, $step['tool_calls']);

                return $step;
            }, $steps);

            if ($redacted !== $steps) {
                $this->table($this->messagesTable())->where('id', $row->id)->update(['steps' => json_encode($redacted)]);
            }
        }
    }
}
