<?php

declare(strict_types=1);

use App\Ai\Agents\AppAssistant;
use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Ai\AiSensitiveToolArgumentService;
use App\Services\Ai\AiToolApprovalService;
use App\Services\Ai\AiToolRegistryService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\Data\ToolCall;

const AI_SENSITIVE_TOKEN = 'remote-import-token-6f1c';

beforeEach(function () {
    config(['ai.tools.write_enabled' => true, 'ai.tools.write_allow' => ['ImportRemoteJson', 'ManageAiSyncSources']]);
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

/** Starts a chat whose ImportRemoteJson call carries a Bearer token and waits for approval. */
function chatWithTokenAwaitingApproval(): array
{
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanCreateCollections->value]);
    AppAssistant::fake([
        new ToolCall('call_import', 'ImportRemoteJson', ['url' => 'https://example.com/items', 'collection_name' => 'Imported', 'auth_bearer' => AI_SENSITIVE_TOKEN]),
        'Imported.',
    ]);
    test()->actingAs($user);
    $streamed = test()->post(route('ai.chat'), ['message' => 'Import https://example.com/items'])->assertOk()->streamedContent();

    return [$streamed, (string) Conversation::query()->value('id')];
}

function storedSteps(): string
{
    return DB::table('agent_conversation_messages')->pluck('steps')->implode('');
}

it('publishes declared credentials as writeOnly in the tool schema', function (string $tool, string $argument) {
    expect(app(AiToolRegistryService::class)->get($tool)?->inputSchema()['properties'][$argument]['writeOnly'] ?? null)->toBeTrue()
        ->and(app(AiToolRegistryService::class)->get($tool)?->inputSchema()['properties']['url']['writeOnly'] ?? null)->toBeNull();
})->with([
    ['ImportRemoteJson', 'auth_bearer'],
    ['ImportRemoteJson', 'auth_header'],
    ['ManageAiSyncSources', 'auth_bearer'],
]);

it('marks every declared argument with a secret-like name as writeOnly', function () {
    $unmarked = [];

    foreach (app(AiToolRegistryService::class)->all() as $tool) {
        foreach ((array) ($tool->inputSchema()['properties'] ?? []) as $name => $property) {
            if (preg_match('/pass(word)?|secret|token|bearer|auth_header|authori[sz]ation|api_?key|credential|cookie/i', (string) $name) === 1
                && ($property['writeOnly'] ?? false) !== true) {
                $unmarked[] = $tool->name().'.'.$name;
            }
        }
    }

    expect($unmarked)->toBe([]);
});

it('streams and stores a waiting call with its credential sealed, and runs it with the credential once approved', function () {
    [$streamed, $conversationId] = chatWithTokenAwaitingApproval();

    expect($streamed)->toContain('"type":"tool_approval_request"')->not->toContain(AI_SENSITIVE_TOKEN)
        ->and(storedSteps())->toContain('[sealed:')->not->toContain(AI_SENSITIVE_TOKEN);

    Http::fake(['https://example.com/items*' => Http::response(['items' => [['id' => 1, 'name' => 'Alpha']]])]);
    $streamed = $this->post(route('ai.chat'), ['conversation_id' => $conversationId, 'approvals' => [['id' => 'call_import', 'approved' => true]]])
        ->assertOk()->streamedContent();

    Http::assertSent(fn (HttpRequest $request): bool => $request->header('Authorization') === ['Bearer '.AI_SENSITIVE_TOKEN]);
    expect($streamed)->not->toContain(AI_SENSITIVE_TOKEN)
        ->and(storedSteps())->not->toContain(AI_SENSITIVE_TOKEN)->not->toContain('[sealed:')->toContain('[redacted]');
});

it('refuses an approved call whose sealed credential expired, without calling the remote host', function () {
    [, $conversationId] = chatWithTokenAwaitingApproval();
    Http::fake();
    $this->travel(config('ai.tools.approval_ttl_minutes') + 1)->minutes();

    $this->post(route('ai.chat'), ['conversation_id' => $conversationId, 'approvals' => [['id' => 'call_import', 'approved' => true]]])
        ->assertOk()->streamedContent();

    Http::assertNothingSent();
    expect(storedSteps())->toContain('auth_bearer is no longer available');
});

it('seals MCP approval credentials and releases them once, only to the tool and argument they were sealed for', function () {
    $pending = app(AiToolApprovalService::class)->createPending('ImportRemoteJson', ['url' => 'https://example.com/items', 'auth_header' => 'Bearer '.AI_SENSITIVE_TOKEN]);
    $sensitive = app(AiSensitiveToolArgumentService::class);
    $stored = $pending->fresh()->arguments;

    expect(DB::table('pending_tool_calls')->value('arguments'))->not->toContain(AI_SENSITIVE_TOKEN)
        ->and($sensitive->unseal('ManageAiSyncSources', ['auth_bearer' => $stored['auth_header']])[1])->toBe(['auth_bearer'])
        ->and($sensitive->unseal('ImportRemoteJson', $stored))->toBe([[...$stored, 'auth_header' => 'Bearer '.AI_SENSITIVE_TOKEN], []])
        ->and($sensitive->unseal('ImportRemoteJson', $stored)[1])->toBe(['auth_header']);
});
