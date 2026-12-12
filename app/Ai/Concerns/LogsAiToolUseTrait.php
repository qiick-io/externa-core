<?php

namespace App\Ai\Concerns;

use App\Ai\Support\AiActivityLogger;
use App\Models\User;
use App\Services\Ai\AiToolArgumentRedactorService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Tools\Request;
use Stringable;
use Throwable;

/**
 * Concern that wraps AI tool handlers with activity logging.
 */
/**
 * Wraps AI tool execution with activity logging and safe error text responses.
 */
trait LogsAiToolUseTrait
{
    /**
     * Execute a tool callback with activity logging and exception-to-text handling.
     */
    protected function withAiToolLogging(Request $request, callable $callback): Stringable|string
    {
        $user = $this->resolveToolUser();
        $conversationId = $this->resolveConversationId();
        $declared = $this->schema(new JsonSchemaTypeFactory);
        // Undeclared values (a token the model invented) are never logged, only declared ones, redacted.
        $input = $this->redactSensitiveToolInput(array_intersect_key($request->all(), $declared));
        $toolName = class_basename(static::class);
        $undeclared = array_diff(array_map('strval', array_keys($request->all())), array_keys($declared));

        if ($undeclared !== []) {
            // Live and approved calls alike: an argument the schema does not declare (a password the
            // model invented, or one the conversation store removed) means the call never runs. Only
            // identifier-like names are echoed back, because a model-chosen key can itself be a secret.
            $names = array_map(fn (string $name): string => preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $name) === 1 ? $name : '(unnamed)', $undeclared);
            $callback = fn (): string => 'Error: This tool does not accept: '.implode(', ', array_unique($names)).'. Nothing was changed.';
        }

        try {
            $result = $callback();
            $resultText = (string) $result;

            if ($user !== null) {
                AiActivityLogger::tool(
                    $user,
                    $toolName,
                    $input,
                    $resultText,
                    $conversationId,
                    failed: str_starts_with($resultText, 'Error:'),
                    extra: [
                        'surface' => 'chat',
                        'decision' => 'executed',
                        'status' => str_starts_with($resultText, 'Error:') ? 'failed' : 'ok',
                    ],
                );
            }

            return $result;
        } catch (Throwable $exception) {
            $message = 'Error: '.$exception->getMessage();

            if ($user !== null) {
                AiActivityLogger::tool(
                    $user,
                    $toolName,
                    $input,
                    $message,
                    $conversationId,
                    failed: true,
                    extra: [
                        'surface' => 'chat',
                        'decision' => 'failed',
                        'status' => 'failed',
                    ],
                );
            }

            // ponytail: return tool errors as text so chat streaming does not 500 on DB/validation failures
            return $message;
        }
    }

    protected function resolveToolUser(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }

    protected function resolveConversationId(): ?string
    {
        $conversationId = request()->input('conversation_id');

        return is_string($conversationId) && $conversationId !== '' ? $conversationId : null;
    }

    /**
     * Record an AI-driven mutation on a model subject when possible.
     */
    protected function logAiMutation(mixed $subject, string $action): void
    {
        $user = $this->resolveToolUser();

        if ($user === null || ! is_object($subject)) {
            return;
        }

        if (! method_exists($subject, 'getKey')) {
            return;
        }

        AiActivityLogger::mutation(
            $user,
            $subject,
            $action,
            $this->resolveConversationId(),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function redactSensitiveToolInput(array $input): array
    {
        return app(AiToolArgumentRedactorService::class)->redact($input);
    }
}
