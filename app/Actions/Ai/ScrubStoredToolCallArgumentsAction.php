<?php

declare(strict_types=1);

namespace App\Actions\Ai;

use App\Services\Ai\AiToolArgumentAllowlistService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rewrites stored assistant turns so every tool call keeps only the arguments its tool
 * declares. Releases before 1.6 stored the AI user tool's `password` argument, and the raw
 * provider blocks that repeat it, in `agent_conversation_messages.steps`. The read path
 * already hides them; this removes them at rest. Only the `steps` column of rows that held
 * an undeclared argument changes, so running it again changes nothing.
 */
final class ScrubStoredToolCallArgumentsAction
{
    /** Rows read per query, so a large history is never loaded at once. */
    private const int BATCH_SIZE = 200;

    public function __construct(private readonly AiToolArgumentAllowlistService $allowlist) {}

    /**
     * @return int the number of rows rewritten
     */
    public function execute(): int
    {
        $table = DB::connection(config('ai.conversations.connection'))
            ->table(config('ai.conversations.tables.messages', 'agent_conversation_messages'));
        $rewritten = 0;
        /** @var array<string, array<string, true>> $removed argument names by tool name */
        $removed = [];

        (clone $table)->where('role', 'assistant')->select(['id', 'steps'])->chunkById(
            self::BATCH_SIZE,
            function (Collection $rows) use ($table, &$rewritten, &$removed): void {
                foreach ($rows as $row) {
                    $steps = json_decode((string) $row->steps, true);

                    if (! is_array($steps)) {
                        continue;
                    }

                    $clean = array_map($this->allowlistedStep(...), $steps);

                    if ($clean === $steps) {
                        continue;
                    }

                    // A turn written meanwhile went through the allowlisting store already, so a lost race needs no retry.
                    $updated = (clone $table)->where('id', $row->id)->where('steps', $row->steps)->update(['steps' => json_encode($clean)]);

                    if ($updated > 0) {
                        $rewritten++;
                        $this->collectRemovedNames($steps, $clean, $removed);
                    }
                }
            },
        );

        if ($rewritten > 0) {
            activity()
                ->useLog('ai')
                ->event('ai_tool_arguments_scrubbed')
                ->withProperties([
                    'messages_rewritten' => $rewritten,
                    'removed_arguments' => array_map(fn (array $names): array => array_keys($names), $removed),
                ])
                ->log('Undeclared AI tool call arguments removed from stored conversations');
        }

        return $rewritten;
    }

    /**
     * Same rule as AllowlistedConversationStore, on a step as stored rather than as the SDK decodes it.
     */
    private function allowlistedStep(mixed $step): mixed
    {
        if (! is_array($step) || ! is_array($step['tool_calls'] ?? null)) {
            return $step;
        }

        $toolCalls = $this->allowlist->toolCalls($step['tool_calls']);

        return $toolCalls === $step['tool_calls'] ? $step : [...$step, 'tool_calls' => $toolCalls, 'replay_blocks' => []];
    }

    /**
     * Argument names (never values) the rewrite dropped, for the audit entry.
     *
     * @param  array<mixed>  $before
     * @param  array<mixed>  $after
     * @param  array<string, array<string, true>>  $removed
     */
    private function collectRemovedNames(array $before, array $after, array &$removed): void
    {
        foreach ($before as $stepIndex => $step) {
            foreach ((is_array($step) && is_array($step['tool_calls'] ?? null)) ? $step['tool_calls'] : [] as $callIndex => $call) {
                $kept = $after[$stepIndex]['tool_calls'][$callIndex]['arguments'] ?? null;

                if (! is_array($call) || ! is_array($call['arguments'] ?? null) || ! is_array($kept)) {
                    continue;
                }

                foreach (array_keys(array_diff_key($call['arguments'], $kept)) as $name) {
                    $removed[(string) ($call['name'] ?? '')][(string) $name] = true;
                }
            }
        }
    }
}
