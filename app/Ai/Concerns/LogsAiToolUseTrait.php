<?php

namespace App\Ai\Concerns;

use App\Ai\Support\AiActivityLogger;
use App\Models\User;
use App\Services\Ai\AiChatApprovalArgumentsService;
use App\Services\Ai\AiToolArgumentAllowlistService;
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
        $allowlist = app(AiToolArgumentAllowlistService::class);
        $tool = ToolNameResolver::resolve($this);
        $request = $this->withApprovedChatArguments($request, $user, $tool);
        $declared = $this->schema(new JsonSchemaTypeFactory);
        $credentialUrls = $allowlist->credentialUrlArguments($tool, $request->all());
        // Only declared, well-formed values are logged: never a key the model invented or a value of
        // the wrong shape, and a URL only as scheme, host, port and path.
        $input = $this->redactSensitiveToolInput($allowlist->isRegistered($tool)
            ? $allowlist->arguments($tool, $request->all())
            : collect(array_intersect_key($request->all(), $declared))
                ->map(fn (mixed $value, int|string $name): mixed => $allowlist->isUrlArgument((string) $name) && is_string($value) ? $allowlist->storedUrl($value) : $value)
                ->reject(fn (mixed $value): bool => $value === null)
                ->all());
        $toolName = class_basename(static::class);
        $undeclared = array_diff(array_map('strval', array_keys($request->all())), array_keys($declared));

        if ($undeclared !== []) {
            // Live and approved calls alike: an argument the schema does not declare (a password the
            // model invented, or one the conversation store removed) means the call never runs. Only
            // retired names are echoed back; any other model-chosen key could itself be a secret.
            $named = array_values(array_filter($undeclared, fn (string $name): bool => $allowlist->reportableName($tool, $name) !== 'other'));
            $others = count($undeclared) - count($named);
            $listed = implode(', ', [...$named, ...($others > 0 ? [$others.' other '.($others === 1 ? 'argument' : 'arguments')] : [])]);
            $callback = fn (): string => 'Error: This tool does not accept: '.$listed.'. Nothing was changed.';
        } elseif ($credentialUrls !== []) {
            $callback = fn (): string => 'Error: '.implode(', ', $credentialUrls).' must be a public URL without credentials (no user:password@ and no token or key query parameter). Nothing was changed.';
        }

        try {
            // The request goes to the callback: an approved chat call may run with its full URLs.
            $result = $callback($request);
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

    /**
     * An approved chat call is resumed from the stored, cut copy (marked as having lost an
     * argument); when its full URL arguments were kept for that approval, it runs with those.
     */
    private function withApprovedChatArguments(Request $request, ?User $user, string $tool): Request
    {
        if ($user === null || $request->toolCallId() === null || ! array_key_exists(AiToolArgumentAllowlistService::REMOVED_ARGUMENTS_KEY, $request->all())) {
            return $request;
        }

        $conversationId = $this->resolveConversationId();
        $pauseId = request()->attributes->get(AiChatApprovalArgumentsService::PAUSE_ATTRIBUTE);

        if ($conversationId === null || ! is_string($pauseId)) {
            return $request;
        }

        $arguments = app(AiChatApprovalArgumentsService::class)->take($user->id, $conversationId, $pauseId, $request->toolCallId(), $tool, $request->all());

        return $arguments === null ? $request : new Request($arguments, $request->toolCallId(), $request->toolInvocationId());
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
