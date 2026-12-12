<?php

declare(strict_types=1);

namespace App\Actions\Ai;

use App\Services\Ai\AiSensitiveToolArgumentService;
use App\Services\Ai\AiToolArgumentAllowlistService;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Rewrites stored tool calls so they keep no argument their tool does not declare and no
 * credential value. Releases before 1.6 stored the AI user tool's `password` argument, the
 * Bearer token or Authorization header of the remote import and sync source tools, and the raw
 * provider blocks that repeat them, in `agent_conversation_messages.steps`; MCP approvals kept
 * the credentials in `pending_tool_calls.arguments`. The read paths already hide them; this
 * removes them at rest. Only the `steps` or `arguments` column of rows that held such a value
 * changes, so running it again changes nothing.
 */
final class ScrubStoredToolCallArgumentsAction
{
    /** Rows read per query, so a large history is never loaded at once. */
    private const int BATCH_SIZE = 200;

    /** @var array<string, array<string, true>> undeclared argument names dropped, by tool name */
    private array $removed = [];

    /** @var array<string, array<string, true>> credential argument names redacted, by tool name */
    private array $redacted = [];

    public function __construct(
        private readonly AiToolArgumentAllowlistService $allowlist,
        private readonly AiSensitiveToolArgumentService $sensitive,
    ) {}

    /**
     * @return array{messages: int, pending_calls: int} rows rewritten per table
     */
    public function execute(): array
    {
        $this->removed = [];
        $this->redacted = [];
        $messages = $this->scrubMessages();
        $pendingCalls = $this->scrubPendingCalls();

        if ($messages + $pendingCalls > 0) {
            activity()
                ->useLog('ai')
                ->event('ai_tool_arguments_scrubbed')
                ->withProperties([
                    'messages_rewritten' => $messages,
                    'pending_calls_rewritten' => $pendingCalls,
                    'removed_arguments' => array_map(fn (array $names): array => array_keys($names), $this->removed),
                    'redacted_arguments' => array_map(fn (array $names): array => array_keys($names), $this->redacted),
                ])
                ->log('Undeclared and credential AI tool call arguments removed from storage');
        }

        return ['messages' => $messages, 'pending_calls' => $pendingCalls];
    }

    private function scrubMessages(): int
    {
        $table = DB::connection(config('ai.conversations.connection'))
            ->table(config('ai.conversations.tables.messages', 'agent_conversation_messages'));

        return $this->rewrite($table->where('role', 'assistant'), 'steps', function (mixed $steps): mixed {
            if (! is_array($steps)) {
                return $steps;
            }

            $clean = array_map($this->allowlistedStep(...), $steps);

            foreach ($steps as $stepIndex => $step) {
                foreach ((is_array($step) && is_array($step['tool_calls'] ?? null)) ? $step['tool_calls'] : [] as $callIndex => $call) {
                    $after = $clean[$stepIndex]['tool_calls'][$callIndex]['arguments'] ?? null;

                    if (is_array($call) && is_array($call['arguments'] ?? null) && is_array($after)) {
                        $this->collectNames((string) ($call['name'] ?? ''), $call['arguments'], $after);
                    }
                }
            }

            return $clean;
        }, isGuarded: true);
    }

    private function scrubPendingCalls(): int
    {
        return $this->rewrite(DB::table('pending_tool_calls'), 'arguments', function (mixed $arguments, stdClass $row): mixed {
            if (! is_array($arguments)) {
                return $arguments;
            }

            // A sealed value of a call still waiting stays: it holds no credential, only a cache reference.
            $clean = $this->sensitive->redact((string) $row->tool, $arguments);
            $this->collectNames((string) $row->tool, $arguments, $clean);

            return $clean;
        }, isGuarded: false, extraColumns: ['tool']);
    }

    /**
     * Rewrite one JSON column in batches, writing a row only when it changed. With
     * $isGuarded the write also requires the column to be unchanged since the read (a value
     * written since went through the same rules already); text columns only, because
     * PostgreSQL has no equality operator for `json`.
     *
     * @param  callable(mixed, stdClass): mixed  $clean
     * @param  list<string>  $extraColumns
     */
    private function rewrite(Builder $query, string $column, callable $clean, bool $isGuarded, array $extraColumns = []): int
    {
        $rewritten = 0;
        $writer = clone $query;

        $query->select(['id', $column, ...$extraColumns])->chunkById(
            self::BATCH_SIZE,
            function (Collection $rows) use ($writer, $column, $clean, $isGuarded, &$rewritten): void {
                foreach ($rows as $row) {
                    $original = json_decode((string) $row->{$column}, true);
                    $cleaned = $clean($original, $row);

                    if ($cleaned === $original) {
                        continue;
                    }

                    $rewritten += (clone $writer)->where('id', $row->id)
                        ->when($isGuarded, fn (Builder $guarded): Builder => $guarded->where($column, $row->{$column}))
                        ->update([$column => json_encode($cleaned)]);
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

        $toolCalls = $this->allowlist->toolCalls($step['tool_calls']);

        return $toolCalls === $step['tool_calls'] ? $step : [...$step, 'tool_calls' => $toolCalls, 'replay_blocks' => []];
    }

    /**
     * Argument names (never values) the rewrite dropped or redacted, for the audit entry.
     *
     * @param  array<mixed>  $before
     * @param  array<mixed>  $after
     */
    private function collectNames(string $tool, array $before, array $after): void
    {
        foreach ($before as $name => $value) {
            if (! array_key_exists($name, $after)) {
                $this->removed[$tool][(string) $name] = true;
            } elseif ($after[$name] !== $value) {
                $this->redacted[$tool][(string) $name] = true;
            }
        }
    }
}
