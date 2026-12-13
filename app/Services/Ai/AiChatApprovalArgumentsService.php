<?php

declare(strict_types=1);

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Laravel\Ai\Approvals\PendingApproval;
use Throwable;

/**
 * The full URL arguments of a chat tool call that waits for the user's approval. Chat approvals
 * have no row of their own: the SDK keeps the paused call in the conversation steps, which hold
 * only the cut copy (no query string or fragment). The full arguments are kept here instead,
 * encrypted with the app key, bound to the user, the tool call id and the tool, taken once
 * when the approved call runs, forgotten when the approval is resolved, and expired after
 * `ai.tools.approval_ttl_minutes` like an MCP approval. Losing the entry (a cleared cache)
 * fails closed: the approved call is refused, as before.
 */
class AiChatApprovalArgumentsService
{
    private const string KEY_PREFIX = 'ai:chat-approval-arguments:';

    private const string CLAIM_SUFFIX = ':claimed';

    public function __construct(private readonly AiToolArgumentAllowlistService $allowlist) {}

    public function remember(int $userId, PendingApproval $approval): void
    {
        $arguments = $this->allowlist->executionArguments($approval->tool, $approval->arguments);

        if ($arguments === null) {
            return;
        }

        // A new pause starts unclaimed.
        Cache::forget($this->key($userId, $approval->id).self::CLAIM_SUFFIX);
        Cache::put(
            $this->key($userId, $approval->id),
            Crypt::encryptString((string) json_encode(['tool' => $approval->tool, 'arguments' => $arguments])),
            now()->addMinutes($this->ttlMinutes()),
        );
    }

    private function ttlMinutes(): int
    {
        return max(1, (int) config('ai.tools.approval_ttl_minutes', 15));
    }

    /**
     * The full arguments for an approved call, once; null unless the entry exists, names the same
     * tool, and cutting its URLs gives exactly the arguments the call was resumed with.
     *
     * @param  array<mixed>  $storedArguments
     * @return array<mixed>|null
     */
    public function take(int $userId, string $toolCallId, string $tool, array $storedArguments): ?array
    {
        $key = $this->key($userId, $toolCallId);

        // Cache::pull() is a get and a forget: two overlapping resumes could both read the entry.
        // Cache::add() is atomic on every store, so exactly one resume claims it.
        if (! Cache::add($key.self::CLAIM_SUFFIX, true, now()->addMinutes($this->ttlMinutes()))) {
            return null;
        }

        $sealed = Cache::pull($key);

        if (! is_string($sealed)) {
            return null;
        }

        try {
            $entry = json_decode(Crypt::decryptString($sealed), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        $arguments = is_array($entry) && ($entry['tool'] ?? null) === $tool && is_array($entry['arguments'] ?? null) ? $entry['arguments'] : null;

        return $arguments !== null && $this->allowlist->arguments($tool, $arguments) === $this->allowlist->arguments($tool, $storedArguments)
            ? $arguments
            : null;
    }

    public function forget(int $userId, string $toolCallId): void
    {
        Cache::forget($this->key($userId, $toolCallId));
    }

    private function key(int $userId, string $toolCallId): string
    {
        return self::KEY_PREFIX.hash('sha256', $userId.'|'.$toolCallId);
    }
}
