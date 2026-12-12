<?php

namespace App\Ai\Concerns;

use App\Ai\Support\AiActivityLogger;
use App\Contracts\Ai\DeclaresSensitiveArgumentsContract;
use App\Models\User;
use App\Services\Ai\AiSensitiveToolArgumentService;
use App\Services\Ai\AiToolArgumentRedactorService;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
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
        $input = $this->redactSensitiveToolInput($request->all());
        $toolName = class_basename(static::class);
        $undeclared = array_diff(array_map('strval', array_keys($request->all())), array_keys($this->schema(new JsonSchemaTypeFactory)));

        if ($undeclared !== []) {
            // Live and approved calls alike: an argument the schema does not declare (a password the
            // model invented, or one the conversation store removed) means the call never runs.
            $callback = fn (): string => 'Error: This tool does not accept: '.implode(', ', $undeclared).'. Nothing was changed.';
        } elseif ($this instanceof DeclaresSensitiveArgumentsContract) {
            // An approved call carries sealed credentials; a redacted or expired one must not run without it.
            [$arguments, $unavailable] = app(AiSensitiveToolArgumentService::class)->unseal(ToolNameResolver::resolve($this), $request->all());

            foreach ($this->sensitiveArguments() as $name) {
                if (array_key_exists($name, $arguments)) {
                    $request[$name] = $arguments[$name];
                }
            }

            if ($unavailable !== []) {
                $callback = fn (): string => 'Error: '.implode(', ', $unavailable).' is no longer available: credentials are not kept after a call or once its approval expires. Ask the user to provide it again. Nothing was changed.';
            }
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
