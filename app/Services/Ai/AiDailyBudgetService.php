<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Models\Activity;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Models\ConversationMessage;

/**
 * Per-user daily AI budget: the prompt cap (`ai.daily_prompt_limit`) and the token budget
 * (`ai.daily_token_budget`), both 0 = off.
 *
 * "Today" starts at midnight in the app timezone for both counters. Prompts are today's
 * `ai_prompt` activity rows (chat, field translation and item drafts). Tokens are the input +
 * output tokens of today's assistant rows in `agent_conversation_messages` plus the usage
 * recorded on translation and item draft prompts, which keep no conversation.
 */
class AiDailyBudgetService
{
    public const SURFACE_TRANSLATE = 'translate';

    public const SURFACE_ITEM_DRAFT = 'item_draft';

    /**
     * Prompt surfaces without a conversation: their token usage lives on the `ai_prompt` row.
     */
    private const array SURFACES_WITH_LOGGED_USAGE = [self::SURFACE_TRANSLATE, self::SURFACE_ITEM_DRAFT];

    private const int USAGE_BATCH_SIZE = 500;

    public function promptLimit(): int
    {
        return max(0, (int) config('ai.daily_prompt_limit', 0));
    }

    public function tokenBudget(): int
    {
        return max(0, (int) config('ai.daily_token_budget', 0));
    }

    /**
     * Translated reason the user cannot send another prompt today, or null while within budget.
     */
    public function exhaustedMessage(User $user): ?string
    {
        $promptLimit = $this->promptLimit();

        if ($promptLimit > 0 && $this->promptsUsedToday($user) >= $promptLimit) {
            return __('Daily AI prompt limit reached.');
        }

        $tokenBudget = $this->tokenBudget();

        if ($tokenBudget > 0 && $this->tokensUsedToday($user) >= $tokenBudget) {
            return __('Daily AI token budget reached.');
        }

        return null;
    }

    /**
     * Today's usage against the configured limits, or null when no limit is set.
     *
     * @return array{prompts_used: int, prompt_limit: int|null, tokens_used: int, token_budget: int|null}|null
     */
    public function usage(User $user): ?array
    {
        $promptLimit = $this->promptLimit();
        $tokenBudget = $this->tokenBudget();

        if ($promptLimit === 0 && $tokenBudget === 0) {
            return null;
        }

        return [
            'prompts_used' => $this->promptsUsedToday($user),
            'prompt_limit' => $promptLimit > 0 ? $promptLimit : null,
            'tokens_used' => $this->tokensUsedToday($user),
            'token_budget' => $tokenBudget > 0 ? $tokenBudget : null,
        ];
    }

    public function promptsUsedToday(User $user): int
    {
        return $this->todaysPrompts($user)->count();
    }

    public function tokensUsedToday(User $user): int
    {
        $conversationTokens = ConversationMessage::query()
            ->where('participant_type', $user->getMorphClass())
            ->where('participant_id', $user->id)
            ->where('role', 'assistant')
            ->where('created_at', '>=', now()->startOfDay())
            ->select(['id', 'usage'])
            ->lazyById(self::USAGE_BATCH_SIZE)
            ->sum(fn (ConversationMessage $message): int => $this->totalTokens($message->getRawOriginal('usage')));

        // The usage counts live in JSON payloads without a portable SQL sum, so read them in id pages.
        $loggedPromptTokens = $this->todaysPrompts($user)
            ->whereIn('properties->surface', self::SURFACES_WITH_LOGGED_USAGE)
            ->select(['id', 'properties'])
            ->lazyById(self::USAGE_BATCH_SIZE)
            ->sum(fn (Activity $activity): int => $this->totalTokens(data_get($activity->properties, 'usage')));

        return (int) $conversationTokens + (int) $loggedPromptTokens;
    }

    /**
     * @return Builder<Activity>
     */
    private function todaysPrompts(User $user): Builder
    {
        return Activity::query()
            ->where('log_name', 'ai')
            ->where('event', 'ai_prompt')
            ->where('causer_type', $user->getMorphClass())
            ->where('causer_id', $user->id)
            ->where('created_at', '>=', now()->startOfDay());
    }

    /**
     * Input + output tokens of a laravel/ai usage payload (`{"input_tokens":…,"output_tokens":…}`).
     */
    private function totalTokens(mixed $usage): int
    {
        if (is_string($usage)) {
            $usage = json_decode($usage, true);
        }

        if (! is_array($usage)) {
            return 0;
        }

        // Activity entries carry the logged names; messages and entries from before 1.6.0 the payload names.
        $input = $usage['input_token_count'] ?? $usage['input_tokens'] ?? 0;
        $output = $usage['output_token_count'] ?? $usage['output_tokens'] ?? 0;

        return (is_numeric($input) ? (int) $input : 0) + (is_numeric($output) ? (int) $output : 0);
    }

    /**
     * The token counts of a usage payload under names the audit log keeps: it redacts a number whose
     * name contains `token` unless the name ends in `_count`.
     *
     * @param  array<array-key, mixed>  $usage
     * @return array{input_token_count: int, output_token_count: int}
     */
    public static function loggedUsage(array $usage): array
    {
        $input = $usage['input_tokens'] ?? 0;
        $output = $usage['output_tokens'] ?? 0;

        return [
            'input_token_count' => is_numeric($input) ? (int) $input : 0,
            'output_token_count' => is_numeric($output) ? (int) $output : 0,
        ];
    }
}
