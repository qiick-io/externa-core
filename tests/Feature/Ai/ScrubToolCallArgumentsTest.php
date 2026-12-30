<?php

declare(strict_types=1);

use App\Ai\Agents\AppAssistant;
use App\Models\Activity;
use App\Models\PendingToolCall;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const SCRUB_PASSWORD = 'harbour-lantern-copper';

/**
 * A row as Externa 1.5.x stored it: ManageUsers still declared `password`, so the call kept it,
 * and a paused turn kept the provider's raw tool_use block, which repeats the arguments.
 *
 * @param  array<string, mixed>  $arguments
 */
function storeReleasedAssistantRow(User $user, array $arguments, string $status = 'completed', string $tool = 'ManageUsers'): string
{
    $conversationId = (string) Str::uuid7();
    $user->conversations()->create(['id' => $conversationId, 'title' => 'Users']);
    $id = (string) Str::uuid7();

    DB::table('agent_conversation_messages')->insert([
        'id' => $id,
        'conversation_id' => $conversationId,
        'participant_type' => $user->getMorphClass(),
        'participant_id' => $user->id,
        'agent' => AppAssistant::class,
        'role' => 'assistant',
        'content' => 'Created the user.',
        'attachments' => '[]',
        'steps' => json_encode([
            [
                'content' => '',
                'tool_calls' => [['id' => 'call_1', 'name' => $tool, 'arguments' => $arguments, 'result' => '{"ok":true}']],
                'reasoning' => '',
                'replay_blocks' => [['type' => 'tool_use', 'id' => 'call_1', 'name' => $tool, 'input' => $arguments]],
                'provider_tool_calls' => [],
            ],
            ['content' => 'Created the user.', 'tool_calls' => [], 'reasoning' => '', 'replay_blocks' => [['type' => 'text', 'text' => 'Created the user.']], 'provider_tool_calls' => []],
        ]),
        'usage' => '{"prompt_tokens":10}',
        'meta' => '{"provider":"anthropic"}',
        'status' => $status,
        'created_at' => '2026-11-01 10:00:00',
        'updated_at' => '2026-11-01 10:00:00',
    ]);

    return $id;
}

it('removes undeclared arguments and their replay blocks at rest and changes nothing else', function () {
    $user = User::factory()->create();
    $leaked = storeReleasedAssistantRow($user, ['action' => 'create', 'email' => 'new.person@example.com', 'password' => SCRUB_PASSWORD], 'paused');
    $clean = storeReleasedAssistantRow($user, ['action' => 'list', 'query' => 'ada']);
    $before = DB::table('agent_conversation_messages')->get()->keyBy('id');

    $this->artisan('externa:scrub-ai-tool-call-arguments')->expectsOutput('Rewrote 1 stored AI message(s) and 0 pending tool call(s).')->assertSuccessful();

    $after = DB::table('agent_conversation_messages')->get()->keyBy('id');
    $steps = json_decode((string) $after[$leaked]->steps, true);

    expect($after[$leaked]->steps)->not->toContain(SCRUB_PASSWORD)
        ->and($steps[0]['tool_calls'][0]['arguments'])->toBe(['action' => 'create', 'email' => 'new.person@example.com', 'undeclared_arguments_removed' => true])
        ->and($steps[0]['tool_calls'][0]['result'])->toBe('{"ok":true}')
        ->and($steps[0]['replay_blocks'])->toBe([])
        ->and($steps[1]['replay_blocks'])->toBe([['type' => 'text', 'text' => 'Created the user.']])
        ->and(Arr::except((array) $after[$leaked], ['steps']))->toBe(Arr::except((array) $before[$leaked], ['steps']))
        ->and((array) $after[$clean])->toBe((array) $before[$clean]);

    $audit = Activity::query()->where('log_name', 'ai')->where('event', 'ai_tool_arguments_scrubbed')->sole();
    expect(Arr::only($audit->properties->all(), ['messages_rewritten', 'removed_arguments']))->toEqual(['messages_rewritten' => 1, 'removed_arguments' => ['ManageUsers' => ['password']]])
        ->and(json_encode($audit->properties))->not->toContain(SCRUB_PASSWORD);
});

it('removes the old credential arguments from stored turns and MCP approvals, with bounded audit names', function () {
    $user = User::factory()->create();
    $row = storeReleasedAssistantRow($user, ['url' => 'https://example.com/items', 'auth_bearer' => SCRUB_PASSWORD, 'tok_'.str_replace('-', '_', SCRUB_PASSWORD) => 'x', 'collection_name' => ['note' => SCRUB_PASSWORD]], 'completed', 'ImportRemoteJson');
    $leakedCall = PendingToolCall::factory()->create(['tool' => 'ImportRemoteJson', 'arguments' => ['url' => 'https://example.com/items', 'auth_header' => 'Bearer '.SCRUB_PASSWORD]]);
    $forgedMarker = PendingToolCall::factory()->create(['tool' => 'ManageAiSyncSources', 'arguments' => ['action' => 'list', 'undeclared_arguments_removed' => [SCRUB_PASSWORD]]]);
    $otherCall = PendingToolCall::factory()->create();
    $before = DB::table('pending_tool_calls')->get()->keyBy('id');

    $this->artisan('externa:scrub-ai-tool-call-arguments')->expectsOutput('Rewrote 1 stored AI message(s) and 2 pending tool call(s).')->assertSuccessful();

    $steps = json_decode((string) DB::table('agent_conversation_messages')->where('id', $row)->value('steps'), true);
    $after = DB::table('pending_tool_calls')->get()->keyBy('id');

    expect($steps[0]['tool_calls'][0]['arguments'])->toBe(['url' => 'https://example.com/items', 'undeclared_arguments_removed' => true])
        ->and($steps[0]['replay_blocks'])->toBe([])
        ->and($leakedCall->fresh()->arguments)->toBe(['url' => 'https://example.com/items', 'undeclared_arguments_removed' => true])
        ->and($forgedMarker->fresh()->arguments)->toBe(['action' => 'list', 'undeclared_arguments_removed' => true])
        ->and(Arr::except((array) $after[$leakedCall->id], ['arguments']))->toBe(Arr::except((array) $before[$leakedCall->id], ['arguments']))
        ->and((array) $after[$otherCall->id])->toBe((array) $before[$otherCall->id]);

    $audit = Activity::query()->where('event', 'ai_tool_arguments_scrubbed')->sole();
    expect(Arr::only($audit->properties->all(), ['messages_rewritten', 'pending_calls_rewritten', 'removed_arguments']))->toEqual([
        'messages_rewritten' => 1,
        'pending_calls_rewritten' => 2,
        'removed_arguments' => ['ImportRemoteJson' => ['auth_bearer', 'other', 'collection_name', 'auth_header']],
    ])->and(json_encode($audit->properties))->not->toContain(SCRUB_PASSWORD);
});

it('never binds the old value of a row it rewrites', function () {
    storeReleasedAssistantRow(User::factory()->create(), ['url' => 'https://example.com/items', 'auth_bearer' => SCRUB_PASSWORD], 'completed', 'ImportRemoteJson');
    DB::enableQueryLog();

    $this->artisan('externa:scrub-ai-tool-call-arguments')->assertSuccessful();

    expect(json_encode(DB::getQueryLog()))->not->toContain(SCRUB_PASSWORD);
});

it('changes nothing and writes no audit entry when run again', function () {
    storeReleasedAssistantRow(User::factory()->create(), ['action' => 'create', 'email' => 'new.person@example.com', 'password' => SCRUB_PASSWORD]);
    PendingToolCall::factory()->create(['tool' => 'ImportRemoteJson', 'arguments' => ['url' => 'https://example.com/items', 'auth_header' => 'Bearer '.SCRUB_PASSWORD]]);
    $this->artisan('externa:scrub-ai-tool-call-arguments')->expectsOutput('Rewrote 1 stored AI message(s) and 1 pending tool call(s).')->assertSuccessful();
    $once = [DB::table('agent_conversation_messages')->pluck('steps')->all(), DB::table('pending_tool_calls')->pluck('arguments')->all()];

    $this->artisan('externa:scrub-ai-tool-call-arguments')->expectsOutput('Rewrote 0 stored AI message(s) and 0 pending tool call(s).')->assertSuccessful();

    expect([DB::table('agent_conversation_messages')->pluck('steps')->all(), DB::table('pending_tool_calls')->pluck('arguments')->all()])->toBe($once)
        ->and(Activity::query()->where('event', 'ai_tool_arguments_scrubbed')->count())->toBe(1);
});

it('runs the cleanup once through the upgrade migration', function () {
    storeReleasedAssistantRow(User::factory()->create(), ['action' => 'create', 'email' => 'new.person@example.com', 'password' => SCRUB_PASSWORD]);

    (require database_path('migrations/2026_12_12_120000_scrub_undeclared_ai_tool_call_arguments.php'))->up();

    expect(DB::table('agent_conversation_messages')->pluck('steps')->implode(''))->not->toContain(SCRUB_PASSWORD);
});
