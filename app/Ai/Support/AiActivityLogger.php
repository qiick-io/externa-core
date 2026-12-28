<?php

declare(strict_types=1);

namespace App\Ai\Support;

use App\Data\Api\ApiAccessData;
use App\Models\User;
use App\Services\Ai\AiDailyBudgetService;
use App\Services\Ai\AiToolArgumentAllowlistService;
use App\Services\Ai\AiToolArgumentRedactorService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Writes AI prompts, responses, tool calls, and mutations to the activity log.
 */
class AiActivityLogger
{
    private const MAX_TEXT_LENGTH = 4000;

    /** The encoded size of one part of an entry, such as the tool input, in bytes. */
    private const int MAX_PART_BYTES = 65_536;

    /**
     * Log an AI prompt to the activity log. These rows are what the daily prompt cap counts.
     *
     * @param  array<string, mixed>  $extra  e.g. `surface` and token `usage` for prompts without a conversation
     */
    public static function prompt(User $user, string $prompt, ?string $conversationId = null, array $extra = []): void
    {
        if (is_array($extra['usage'] ?? null)) {
            $extra['usage'] = AiDailyBudgetService::loggedUsage($extra['usage']);
        }

        activity()
            ->causedBy($user)
            ->useLog('ai')
            ->event('ai_prompt')
            ->withProperties(self::bounded([
                'conversation_id' => $conversationId,
                'prompt' => $prompt,
                ...$extra,
            ]))
            ->log('AI prompt');
    }

    /**
     * Log an AI model response to the activity log.
     */
    public static function response(
        User $user,
        string $response,
        ?string $conversationId = null,
        ?string $provider = null,
        ?string $model = null,
    ): void {
        activity()
            ->causedBy($user)
            ->useLog('ai')
            ->event('ai_response')
            ->withProperties(self::bounded([
                'conversation_id' => $conversationId,
                'response' => $response,
                'provider' => $provider,
                'model' => $model,
            ]))
            ->log('AI response');
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $extra
     */
    public static function tool(
        User $user,
        string $tool,
        array $input,
        string $result,
        ?string $conversationId = null,
        bool $failed = false,
        array $extra = [],
    ): void {
        $redacted = app(AiToolArgumentRedactorService::class)->redact($input);

        activity()
            ->causedBy($user)
            ->useLog('ai')
            ->event('ai_tool')
            ->withProperties(self::bounded([
                'authorising_key_id' => self::currentApiKeyId(),
                ...array_filter(['oauth_client_name' => self::currentOAuthClientName()]),
                'tool' => $tool,
                'input' => $redacted,
                'result' => $result,
                'conversation_id' => $conversationId,
                'failed' => $failed,
                ...$extra,
            ]))
            ->log($failed ? 'AI tool failed' : 'AI tool');
    }

    /**
     * The API key the current request authenticated with (MCP, public API), so a tool decision
     * names the key that authorised it; null for session users. Callers that know better (an
     * approved call names the key that asked for it) pass `authorising_key_id` in `$extra`. The
     * `api_key_id` of the entry is the server's own record of the request.
     */
    private static function currentApiKeyId(): ?string
    {
        return app()->bound(ApiAccessData::class) ? app(ApiAccessData::class)->apiKey?->uuid : null;
    }

    /**
     * When the request authenticated with an OAuth access token (#802), the name of the client it was
     * issued to, so the entry names the connector and not only the grant. Null for API keys and
     * session users.
     */
    private static function currentOAuthClientName(): ?string
    {
        $apiKey = app()->bound(ApiAccessData::class) ? app(ApiAccessData::class)->apiKey : null;

        return $apiKey?->isOAuthGrant() === true ? $apiKey->name : null;
    }

    /**
     * Full audit trail for registry/MCP/chat tool decisions (always logged when an actor exists).
     * The causer is the requester; a human-approved call also names its `approver_id`, flags
     * `is_self_approval` when the requester approved it, and is timed by the entry's `created_at`.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $extra
     */
    public static function toolDecision(
        ?User $actor,
        string $tool,
        array $arguments,
        string $decision,
        string $status,
        string $surface = 'chat',
        ?User $approver = null,
        ?string $result = null,
        ?string $pendingId = null,
        ?string $conversationId = null,
        array $extra = [],
    ): void {
        // Approval events and the MCP executor pass arguments as the model sent them: keep only
        // the declared, well-formed ones with URLs cut to scheme, host, port and path; an unknown
        // tool has no schema to filter with, so none is recorded.
        $allowlist = app(AiToolArgumentAllowlistService::class);
        $arguments = $allowlist->isRegistered($tool) ? $allowlist->arguments($tool, $arguments) : [];
        $redacted = app(AiToolArgumentRedactorService::class)->redact($arguments);

        $logger = activity()
            ->useLog('ai')
            ->event('ai_tool')
            ->withProperties(self::bounded([
                'authorising_key_id' => self::currentApiKeyId(),
                ...array_filter(['oauth_client_name' => self::currentOAuthClientName()]),
                'tool' => $tool,
                'input' => $redacted,
                'arguments' => $redacted,
                'decision' => $decision,
                'status' => $status,
                'surface' => $surface,
                'approver_id' => $approver?->id,
                // Self-approval is intended (#441): the requester is the human who owns the agent's
                // key, and an API key cannot approve. The flag keeps it visible in the audit trail.
                'is_self_approval' => $approver !== null && $actor !== null && $actor->is($approver),
                'pending_id' => $pendingId,
                'result' => $result,
                'conversation_id' => $conversationId,
                'failed' => in_array($status, ['denied', 'failed', 'rejected', 'expired'], true),
                ...$extra,
            ]));

        if ($actor instanceof User) {
            $logger->causedBy($actor);
        }

        $logger->log(sprintf('AI tool %s (%s)', $decision, $status));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public static function mutation(
        User $user,
        Model $subject,
        string $action,
        ?string $conversationId = null,
        array $extra = [],
    ): void {
        activity()
            ->causedBy($user)
            ->performedOn($subject)
            ->useLog('ai')
            ->event('ai_mutation')
            ->withProperties(self::bounded([
                'via' => 'ai',
                'conversation_id' => $conversationId,
                'action' => $action,
                ...$extra,
            ]))
            ->log('AI mutation: '.$action);
    }

    /**
     * Keep an entry small whatever the caller sent: a tool argument can hold megabytes, and MySQL
     * cannot sort such rows when an account erasure reads the log.
     *
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function bounded(array $properties): array
    {
        return array_map(function (mixed $value): mixed {
            if (is_string($value)) {
                return self::truncate($value);
            }

            if (! is_array($value)) {
                return $value;
            }

            array_walk_recursive($value, function (mixed &$leaf): void {
                $leaf = is_string($leaf) ? self::truncate($leaf) : $leaf;
            });
            $bytes = strlen((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));

            return $bytes > self::MAX_PART_BYTES ? ['truncated' => true, 'bytes' => $bytes] : $value;
        }, $properties);
    }

    private static function truncate(string $text): string
    {
        return Str::limit($text, self::MAX_TEXT_LENGTH, preserveWords: true);
    }
}
