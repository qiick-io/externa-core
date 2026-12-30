<?php

declare(strict_types=1);

namespace App\Services\Ai;

use DateTimeInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\PendingApproval;
use Throwable;

/**
 * The full URL arguments of a chat tool call that waits for the user's approval. Chat approvals
 * have no row of their own: the SDK keeps the paused call in the conversation steps, which hold
 * only the cut copy (no query string or fragment). The full arguments are kept here instead,
 * encrypted with the app key, taken once when the approved call runs, forgotten when the
 * approval is resolved, and expired after `ai.tools.approval_ttl_minutes` like an MCP approval.
 *
 * Each pause gets a server-generated id, recorded as the conversation's current pause; a resume
 * selects it once when accepted and uses only that pause's copies, then and at resolution. An entry
 * is keyed by and sealed with the user, the conversation, that pause id and the provider's tool
 * call id, so a copy can never be used in another conversation or after a later pause, whatever
 * call ids the provider reuses. A call id that is empty or repeated within one pause keeps
 * nothing. Losing an entry (a cleared cache) fails closed: the approved call is refused.
 */
class AiChatApprovalArgumentsService
{
    private const string KEY_PREFIX = 'ai:chat-approval-arguments:';

    private const string CLAIM_SUFFIX = ':claimed';

    /** Request attribute holding the pause a resume was accepted for (see AiChatController). */
    public const string PAUSE_ATTRIBUTE = 'ai_chat_approval_pause';

    public function __construct(private readonly AiToolArgumentAllowlistService $allowlist) {}

    /**
     * @param  iterable<PendingApproval>  $approvals  every approval of one pause
     */
    public function rememberPause(int $userId, string $conversationId, iterable $approvals): void
    {
        $pauseId = (string) Str::uuid();
        $approvals = collect($approvals);
        $callIdCounts = $approvals->countBy(fn (PendingApproval $approval): string => $approval->id);

        // Replaces any earlier pause of this conversation: its entries can no longer be reached.
        Cache::put($this->pauseKey($userId, $conversationId), $pauseId, $this->expiry());

        foreach ($approvals as $approval) {
            $arguments = $this->allowlist->executionArguments($approval->tool, $approval->arguments);

            if ($arguments === null || $approval->id === '' || $callIdCounts[$approval->id] > 1) {
                continue;
            }

            Cache::put(
                $this->key($userId, $conversationId, $pauseId, $approval->id),
                Crypt::encryptString((string) json_encode([
                    'conversation' => $conversationId,
                    'pause' => $pauseId,
                    'call' => $approval->id,
                    'tool' => $approval->tool,
                    'arguments' => $arguments,
                ])),
                $this->expiry(),
            );
        }
    }

    /**
     * Approving and rejecting a paused turn share this one decision: the first resume request
     * claims the paused turn (its server-generated message id and stored steps), any other gets
     * false and must not record a resolution or run a tool.
     */
    public function claimDecision(int $userId, string $conversationId, string $pausedTurn): bool
    {
        return Cache::add(self::KEY_PREFIX.'decision:'.hash('sha256', implode('|', [$userId, $conversationId, $pausedTurn])), true, $this->expiry());
    }

    /**
     * The pause whose copies a resume may use, selected once when the resume is accepted; a
     * pause published while it streams does not change it.
     */
    public function currentPause(int $userId, string $conversationId): ?string
    {
        $pauseId = Cache::get($this->pauseKey($userId, $conversationId));

        return is_string($pauseId) ? $pauseId : null;
    }

    /**
     * The full arguments for an approved call of the given pause, once; null unless the entry
     * exists, is sealed for this conversation, pause, call and tool, and cutting its URLs gives
     * exactly the arguments the call was resumed with.
     *
     * @param  array<mixed>  $storedArguments
     * @return array<mixed>|null
     */
    public function take(int $userId, string $conversationId, string $pauseId, string $toolCallId, string $tool, array $storedArguments): ?array
    {
        if ($toolCallId === '') {
            return null;
        }

        $key = $this->key($userId, $conversationId, $pauseId, $toolCallId);

        // Cache::pull() is a get and a forget: two overlapping resumes could both read the entry.
        // Cache::add() is atomic on every store, so exactly one resume claims it.
        if (! Cache::add($key.self::CLAIM_SUFFIX, true, $this->expiry())) {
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

        $isBound = is_array($entry)
            && ($entry['conversation'] ?? null) === $conversationId
            && ($entry['pause'] ?? null) === $pauseId
            && ($entry['call'] ?? null) === $toolCallId
            && ($entry['tool'] ?? null) === $tool
            && is_array($entry['arguments'] ?? null);

        return $isBound && $this->allowlist->arguments($tool, $entry['arguments']) === $this->allowlist->arguments($tool, $storedArguments)
            ? $entry['arguments']
            : null;
    }

    /**
     * Forgets the copy of the given pause only: a later pause may reuse the provider's call id.
     */
    public function forget(int $userId, string $conversationId, string $pauseId, string $toolCallId): void
    {
        Cache::forget($this->key($userId, $conversationId, $pauseId, $toolCallId));
    }

    private function expiry(): DateTimeInterface
    {
        return now()->addMinutes(max(1, (int) config('ai.tools.approval_ttl_minutes', 15)));
    }

    private function pauseKey(int $userId, string $conversationId): string
    {
        return self::KEY_PREFIX.'pause:'.hash('sha256', $userId.'|'.$conversationId);
    }

    private function key(int $userId, string $conversationId, string $pauseId, string $toolCallId): string
    {
        return self::KEY_PREFIX.hash('sha256', implode('|', [$userId, $conversationId, $pauseId, $toolCallId]));
    }
}
