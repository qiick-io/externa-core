<?php

declare(strict_types=1);

namespace App\Actions\Ai;

use App\Services\Ai\AiToolArgumentAllowlistService;
use App\Services\Ai\AiToolRegistryService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Rewrites stored tool calls so they keep only the arguments their tool declares. Releases
 * before 1.6 stored arguments the tools no longer accept: the AI user tool's `password`, the
 * `auth_bearer` and `auth_header` credentials of the remote import and sync source tools, and
 * the raw provider blocks that repeat them, in `agent_conversation_messages.steps`, and MCP
 * approvals kept them in `pending_tool_calls.arguments`. The read paths already hide them;
 * this removes them at rest. Only the `steps` or `arguments` column of rows that held such an
 * argument changes, so running it again changes nothing.
 */
final class ScrubStoredToolCallArgumentsAction
{
    /** Rows read per query, so a large history is never loaded at once. */
    private const int BATCH_SIZE = 200;

    /** Argument names the audit entry may quote; any other model-chosen key is counted as "(unnamed)". */
    private const string REPORTABLE_NAME = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/';

    /** Distinct names kept per tool for the audit entry, so a hostile history cannot grow it without bound. */
    private const int MAX_REPORTED_NAMES = 50;

    /** @var array<string, array<string, true>> removed argument names, by tool name */
    private array $removed = [];

    public function __construct(
        private readonly AiToolArgumentAllowlistService $allowlist,
        private readonly AiToolRegistryService $registry,
    ) {}

    /**
     * @return array{messages: int, pending_calls: int} rows rewritten per table
     */
    public function execute(): array
    {
        $this->removed = [];

        $messages = $this->rewrite(
            DB::connection(config('ai.conversations.connection')),
            config('ai.conversations.tables.messages', 'agent_conversation_messages'),
            'steps',
            fn (mixed $steps): mixed => is_array($steps) ? array_map($this->allowlistedStep(...), $steps) : $steps,
            ['role' => 'assistant'],
        );

        $pendingCalls = $this->rewrite(
            DB::connection(),
            'pending_tool_calls',
            'arguments',
            fn (mixed $arguments, stdClass $row): mixed => is_array($arguments) ? $this->allowlisted((string) $row->tool, $arguments) : $arguments,
            [],
            ['tool'],
        );

        if ($messages + $pendingCalls > 0) {
            activity()
                ->useLog('ai')
                ->event('ai_tool_arguments_scrubbed')
                ->withProperties([
                    'messages_rewritten' => $messages,
                    'pending_calls_rewritten' => $pendingCalls,
                    'removed_arguments' => array_map(fn (array $names): array => array_keys($names), $this->removed),
                ])
                ->log('Undeclared AI tool call arguments removed from storage');
        }

        return ['messages' => $messages, 'pending_calls' => $pendingCalls];
    }

    /**
     * Rewrite one JSON column in batches. Each changed row is re-read under a row lock in its own
     * short transaction and written by id only if it still holds what was read, so the old value
     * (which may hold a credential) is never a query binding that an error message could print.
     *
     * @param  callable(mixed, stdClass): mixed  $clean
     * @param  array<string, string>  $where
     * @param  list<string>  $extraColumns
     */
    private function rewrite(ConnectionInterface $connection, string $table, string $column, callable $clean, array $where, array $extraColumns = []): int
    {
        $rewritten = 0;

        $connection->table($table)->where($where)->select(['id', $column, ...$extraColumns])->chunkById(
            self::BATCH_SIZE,
            function (Collection $rows) use ($connection, $table, $column, $clean, &$rewritten): void {
                foreach ($rows as $row) {
                    $original = json_decode((string) $row->{$column}, true);
                    $cleaned = $clean($original, $row);

                    if ($cleaned === $original) {
                        continue;
                    }

                    $rewritten += $connection->transaction(function () use ($connection, $table, $column, $row, $cleaned): int {
                        $current = $connection->table($table)->where('id', $row->id)->lockForUpdate()->value($column);

                        // Changed meanwhile: the writer went through the allowlisting store already.
                        if ($current !== $row->{$column}) {
                            return 0;
                        }

                        return $connection->table($table)->where('id', $row->id)->update([$column => json_encode($cleaned)]);
                    });
                }
            },
        );

        return $rewritten;
    }

    /**
     * Same rule as AllowlistedConversationStore reading a turn, on a step as stored rather than as the SDK decodes it.
     */
    private function allowlistedStep(mixed $step): mixed
    {
        if (! is_array($step) || ! is_array($step['tool_calls'] ?? null)) {
            return $step;
        }

        $toolCalls = array_map(fn (mixed $call): mixed => is_array($call) && is_array($call['arguments'] ?? null)
            ? [...$call, 'arguments' => $this->allowlisted((string) ($call['name'] ?? ''), $call['arguments'])]
            : $call, $step['tool_calls']);

        return $toolCalls === $step['tool_calls'] ? $step : [...$step, 'tool_calls' => $toolCalls, 'replay_blocks' => []];
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<mixed>
     */
    private function allowlisted(string $tool, array $arguments): array
    {
        $kept = $this->allowlist->arguments($tool, $arguments);
        // Names only, bounded: tool and argument names are chosen by the model and could hold a secret.
        $reportedTool = $this->registry->get($tool) !== null ? $tool : '(unknown)';

        foreach (array_keys(array_diff_key($arguments, $kept)) as $name) {
            if ($name === AiToolArgumentAllowlistService::REMOVED_ARGUMENTS_KEY || count($this->removed[$reportedTool] ?? []) >= self::MAX_REPORTED_NAMES) {
                continue;
            }

            $reported = preg_match(self::REPORTABLE_NAME, (string) $name) === 1 ? (string) $name : '(unnamed)';
            $this->removed[$reportedTool][$reported] = true;
        }

        return $kept;
    }
}
