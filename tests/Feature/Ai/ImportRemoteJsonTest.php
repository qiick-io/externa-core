<?php

use App\Ai\Agents\AppAssistant;
use App\Ai\Support\SafeRemoteFetcher;
use App\Ai\Tools\ImportRemoteJson;
use App\Data\Ai\AiToolExecutionResultData;
use App\Enums\PendingToolCallStatusEnum;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\CollectionItem;
use App\Models\PendingToolCall;
use App\Models\User;
use App\Services\Ai\AiChatApprovalArgumentsService;
use App\Services\Ai\AiToolApprovalService;
use App\Services\Ai\AiToolArgumentAllowlistService;
use App\Services\Ai\AiToolExecutorService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    config([
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => [
            'ManageCollections',
            'ManageCollectionItems',
            'ImportCollectionCsv',
            'ImportRemoteJson',
            'ManageAiSyncSources',
            'RollbackLastAiTurn',
            'ManageFiles',
            'ManageUsers',
            'ManageRoles',
            'ManageGroups',
            'ExtractPdfText',
        ],
    ]);
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('import remote json tool creates collection fields and items from remote JSON payload', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);

    Http::fake([
        'https://example.com/items/menu*' => Http::response([
            'data' => [
                [
                    'id' => 1,
                    'slug' => 'home',
                    'status' => 'published',
                    'translations' => [
                        ['language' => 'it', 'title' => 'Home'],
                    ],
                    'link_rel' => [
                        ['links_id' => 10],
                    ],
                ],
                [
                    'id' => 2,
                    'slug' => 'about',
                    'status' => 'draft',
                    'translations' => [
                        ['language' => 'it', 'title' => 'Chi siamo'],
                    ],
                    'link_rel' => [],
                ],
            ],
        ], 200, ['Content-Type' => 'application/json']),
    ]);

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'https://example.com/items/menu?limit=-1',
        'collection_name' => 'remote-menu',
        'limit' => 50,
    ]));

    expect($result)->toContain('"ok": true')
        ->and($result)->toContain('"collection_created": true')
        ->and($result)->toContain('"created": 2')
        ->and($result)->toContain('translations');

    $collection = Collection::query()->where('name', 'remote-menu')->first();

    expect($collection)->not->toBeNull()
        ->and($collection->fields()->count())->toBeGreaterThanOrEqual(4)
        ->and(CollectionItem::query()->where('collection_id', $collection->id)->count())->toBe(2);

    // PostgreSQL does not guarantee row order without ORDER BY; assert the home item by slug.
    $homeItem = CollectionItem::query()
        ->where('collection_id', $collection->id)
        ->with('fieldValues.field')
        ->get()
        ->first(function (CollectionItem $item): bool {
            $slug = $item->fieldValues
                ->first(fn ($fieldValue) => $fieldValue->field?->name === 'slug')
                ?->value;

            return $slug === 'home';
        });

    expect($homeItem)->not->toBeNull();

    $valuesByField = $homeItem->fieldValues->mapWithKeys(
        fn ($value) => [$value->field->name => $value->value]
    );

    expect($valuesByField['slug'] ?? null)->toBe('home')
        ->and($valuesByField['status'] ?? null)->toBe('published')
        ->and($valuesByField['translations'] ?? null)->toContain('Home');

    expect(Activity::query()->where('event', 'ai_tool')->where('log_name', 'ai')->exists())->toBeTrue();
});

test('import remote json tool blocks localhost ssrf urls', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);

    Http::fake();

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'http://127.0.0.1/secret.json',
        'collection_name' => 'ssrf-test',
    ]));

    expect($result)->toContain('SSRF')
        ->and(Collection::query()->where('name', 'ssrf-test')->exists())->toBeFalse();

    Http::assertNothingSent();
});

test('import remote json tool denies without create permission', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowCollections->value,
    ]);
    $this->actingAs($user);

    Http::fake([
        'https://example.com/*' => Http::response(['data' => [['id' => 1]]], 200),
    ]);

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'https://example.com/items/menu',
        'collection_name' => 'denied-remote',
    ]));

    expect($result)->toContain('Missing permission')
        ->and(Collection::query()->where('name', 'denied-remote')->exists())->toBeFalse();

    Http::assertNothingSent();
});

test('import remote json tool takes no credentials and never logs one it is given', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);
    Http::fake();
    $secret = 'super-secret-token-value-xyz';

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'https://example.com/items',
        'collection_name' => 'auth-import',
        'auth_bearer' => $secret,
        'auth_header' => 'Bearer '.$secret,
        'tok_'.str_replace('-', '_', $secret) => 'x',
    ]));

    $properties = Activity::query()->where('event', 'ai_tool')->where('log_name', 'ai')->latest('id')->sole()->properties->toArray();

    expect((new ImportRemoteJson)->schema(new JsonSchemaTypeFactory))->not->toHaveKeys(['auth_bearer', 'auth_header'])
        ->and($result)->toBe('Error: This tool does not accept: auth_bearer, auth_header, 1 other argument. Nothing was changed.')
        ->and(json_encode($properties))->not->toContain($secret);
    Http::assertNothingSent();
});

test('import remote json tool is only registered with create permission', function () {
    $withCreate = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);

    expect(collect((new AppAssistant($withCreate))->tools())->map(fn ($tool) => $tool::class)->all())
        ->toContain(ImportRemoteJson::class);

    $withoutCreate = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowCollections->value,
    ]);

    expect(collect((new AppAssistant($withoutCreate))->tools())->map(fn ($tool) => $tool::class)->all())
        ->not->toContain(ImportRemoteJson::class);
});

test('import remote json tool imports a deep directus menu export from a recorded fixture', function () {
    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]);
    $this->actingAs($user);

    // Recorded shape of a Directus `items/menu` export with nested relations expanded
    // (`fields=*,translations.*,link_rel.links_id.*,...&limit=-1`); it replaces a test
    // that called a live endpoint and skipped itself whenever the network failed (#288).
    Http::fake([
        'https://example.com/items/menu*' => Http::response(
            json_decode((string) file_get_contents(base_path('tests/Fixtures/cms/directus-menu-deep.json')), true),
        ),
    ]);

    $result = (string) (new ImportRemoteJson)->handle(new Request([
        'url' => 'https://example.com/items/menu?fields=*,translations.*,link_rel.*,link_rel.links_id.*,link_rel.links_id.translations.*,link_rel.links_id.pages_rel.*,link_rel.links_id.pages_rel.translations.*&limit=-1',
        'collection_name' => 'directus-menu-deep',
        'limit' => 20,
    ]));

    $decoded = json_decode($result, true);

    expect($decoded)->toBeArray()
        ->and($decoded['ok'] ?? null)->toBeTrue()
        ->and($decoded['created'] ?? null)->toBe(3);

    $collection = Collection::query()->where('name', 'directus-menu-deep')->firstOrFail();

    expect(CollectionItem::query()->where('collection_id', $collection->id)->count())->toBe(3);
});

test('a failed remote request logs and reports no client message, which can quote request headers', function () {
    Log::spy();
    Http::fake(fn () => throw new ConnectionException('Invalid header value: Bearer leaked-sync-token'));

    try {
        SafeRemoteFetcher::get('https://93.184.216.34/items', 1024, headers: ['Authorization' => 'Bearer leaked-sync-token']);
        $thrown = null;
    } catch (RuntimeException $exception) {
        $thrown = $exception;
    }

    expect($thrown?->getMessage())->toBe('Remote download failed.')
        ->and($thrown?->getPrevious())->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ! str_contains((string) json_encode($context), 'leaked-sync-token'));
});

test('import remote json tool refuses a URL with credentials before fetching or logging it', function (string $url) {
    $this->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]));
    Http::fake();

    $result = (string) (new ImportRemoteJson)->handle(new Request(['url' => $url, 'collection_name' => 'leaky']));

    expect($result)->toStartWith('Error: url must be a public URL without credentials')
        ->and(json_encode(Activity::query()->where('event', 'ai_tool')->sole()->properties))->not->toContain('url-secret-77');
    Http::assertNothingSent();
})->with([
    'user info' => 'https://importer:url-secret-77@example.com/items',
    'token query' => 'https://example.com/items?access_token=url-secret-77',
    'key query' => 'https://example.com/items?page=2&key=url-secret-77',
]);

test('import remote json tool logs no declared value of the wrong shape', function () {
    $this->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateCollections->value,
    ]));
    Http::fake(['https://example.com/items*' => Http::response(['items' => [['id' => 1, 'name' => 'Alpha']]])]);

    (new ImportRemoteJson)->handle(new Request(['url' => 'https://example.com/items', 'collection_name' => ['note' => 'shape-secret-19']]));

    expect(json_encode(Activity::query()->where('event', 'ai_tool')->sole()->properties))->not->toContain('shape-secret-19');
});

test('an approved chat import runs with its full URL while every recorded copy lacks the query', function () {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanCreateCollections->value]);
    Http::fake(['https://example.com/*' => Http::response(['data' => [['id' => 1, 'title' => 'Paged']]], 200)]);
    AppAssistant::fake([
        new ToolCall('call_import', 'ImportRemoteJson', ['url' => 'https://example.com/items?page=2&filter=published', 'collection_name' => 'paged']),
        'Imported.',
    ]);
    $this->actingAs($user);

    $streamed = $this->post(route('ai.chat'), ['message' => 'Import page 2'])->assertOk()->streamedContent();
    $conversationId = (string) Conversation::query()->value('id');

    $this->post(route('ai.chat'), ['conversation_id' => $conversationId, 'approvals' => [['id' => 'call_import', 'approved' => true]]])
        ->assertOk()->streamedContent();

    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://example.com/items?page=2&filter=published');
    expect(Collection::query()->where('name', 'paged')->exists())->toBeTrue()
        ->and($streamed)->not->toContain('page=2')
        ->and(DB::table('agent_conversation_messages')->pluck('steps')->implode(''))->not->toContain('page=2')
        ->and(Activity::query()->pluck('properties')->toJson())->not->toContain('page=2')
        // Single use: a second resume of the same call has nothing left to run with.
        ->and(app(AiChatApprovalArgumentsService::class)->take($user->id, $conversationId, (string) app(AiChatApprovalArgumentsService::class)->currentPause($user->id, $conversationId), 'call_import', 'ImportRemoteJson', ['url' => 'https://example.com/items', 'undeclared_arguments_removed' => true]))->toBeNull();
});

test('resolving a pause leaves the copy of the pause it published, even with a reused call id', function () {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanCreateCollections->value]);
    Http::fake(['https://example.com/*' => Http::response(['data' => [['id' => 1]]], 200)]);
    // The provider reuses the call id, and both URLs cut to the same stored arguments.
    AppAssistant::fake([
        new ToolCall('call_reused', 'ImportRemoteJson', ['url' => 'https://example.com/items?page=1', 'collection_name' => 'paged']),
        new ToolCall('call_reused', 'ImportRemoteJson', ['url' => 'https://example.com/items?page=2', 'collection_name' => 'paged']),
        'Imported both.',
    ]);
    $this->actingAs($user);
    $this->post(route('ai.chat'), ['message' => 'Import pages 1 and 2'])->assertOk()->streamedContent();
    $conversationId = (string) Conversation::query()->value('id');
    $service = app(AiChatApprovalArgumentsService::class);
    $firstPause = $service->currentPause($user->id, $conversationId);

    // The resume runs the first import, then the SDK publishes the second pause before the
    // first one's resolution event.
    $this->post(route('ai.chat'), ['conversation_id' => $conversationId, 'approvals' => [['id' => 'call_reused', 'approved' => true]]])
        ->assertOk()->streamedContent();
    $secondPause = (string) $service->currentPause($user->id, $conversationId);

    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://example.com/items?page=1');
    expect($secondPause)->not->toBe($firstPause)
        ->and($service->take($user->id, $conversationId, $secondPause, 'call_reused', 'ImportRemoteJson', ['url' => 'https://example.com/items', 'collection_name' => 'paged', 'undeclared_arguments_removed' => true]))
        ->toBe(['url' => 'https://example.com/items?page=2', 'collection_name' => 'paged']);
});

test('approving and rejecting a paused turn share one decision', function (bool $isApproved) {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanCreateCollections->value]);
    Http::fake();
    AppAssistant::fake([
        new ToolCall('call_import', 'ImportRemoteJson', ['url' => 'https://example.com/items?page=2', 'collection_name' => 'paged']),
        'Done.',
    ]);
    $this->actingAs($user);
    $this->post(route('ai.chat'), ['message' => 'Import page 2'])->assertOk()->streamedContent();
    $conversationId = (string) Conversation::query()->value('id');
    $paused = ConversationMessage::query()->where('conversation_id', $conversationId)->latest()->latest('id')->firstOrFail();
    $stepsBefore = $paused->steps;

    // Another request for this pause already claimed the decision.
    expect(app(AiChatApprovalArgumentsService::class)->claimDecision($user->id, $conversationId, $paused->id.'|'.hash('sha256', (string) json_encode($paused->steps))))->toBeTrue();

    $this->post(route('ai.chat'), ['conversation_id' => $conversationId, 'approvals' => [['id' => 'call_import', 'approved' => $isApproved]]])
        ->assertConflict();

    Http::assertNothingSent();
    expect($paused->fresh()->steps)->toEqual($stepsBefore);
})->with(['approve' => [true], 'reject' => [false]]);

test('kept chat approval arguments are bound to the user, conversation, pause, call and tool, and used once', function () {
    $service = app(AiChatApprovalArgumentsService::class);
    $full = ['url' => 'https://example.com/items?page=2', 'collection_name' => 'paged'];
    $stored = app(AiToolArgumentAllowlistService::class)->arguments('ImportRemoteJson', $full);
    $approval = new PendingApproval('call_1', 'ImportRemoteJson', $full);
    // A resume uses the pause current when it was accepted.
    $take = fn (int $user, string $conversation, string $call, string $tool, array $arguments): ?array => $service->take($user, $conversation, (string) $service->currentPause($user, $conversation), $call, $tool, $arguments);

    $service->rememberPause(1, 'conv_a', [$approval]);
    expect($take(2, 'conv_a', 'call_1', 'ImportRemoteJson', $stored))->toBeNull()
        ->and($take(1, 'conv_b', 'call_1', 'ImportRemoteJson', $stored))->toBeNull()
        ->and($take(1, 'conv_a', 'call_1', 'ImportRemoteJson', $stored))->toBe($full)
        ->and($take(1, 'conv_a', 'call_1', 'ImportRemoteJson', $stored))->toBeNull();

    $service->rememberPause(1, 'conv_a', [$approval]);
    expect($take(1, 'conv_a', 'call_1', 'ManageAiSyncSources', $stored))->toBeNull();

    $service->rememberPause(1, 'conv_a', [$approval]);
    expect($take(1, 'conv_a', 'call_1', 'ImportRemoteJson', [...$stored, 'url' => 'https://other.example/items']))->toBeNull();

    // A later pause that reuses the provider's call id, with the same cut arguments but another
    // full URL, replaces the earlier pause: only its own copy can run.
    $service->rememberPause(1, 'conv_a', [$approval]);
    $service->rememberPause(1, 'conv_a', [new PendingApproval('call_1', 'ImportRemoteJson', [...$full, 'url' => 'https://example.com/items?page=9'])]);
    expect($take(1, 'conv_a', 'call_1', 'ImportRemoteJson', $stored))->toBe([...$full, 'url' => 'https://example.com/items?page=9']);

    // Resolving an earlier pause forgets only its own copy, never the later pause's.
    $service->rememberPause(1, 'conv_a', [$approval]);
    $earlierPause = (string) $service->currentPause(1, 'conv_a');
    $service->rememberPause(1, 'conv_a', [new PendingApproval('call_1', 'ImportRemoteJson', [...$full, 'url' => 'https://example.com/items?page=9'])]);
    $service->forget(1, 'conv_a', $earlierPause, 'call_1');
    expect($take(1, 'conv_a', 'call_1', 'ImportRemoteJson', $stored))->toBe([...$full, 'url' => 'https://example.com/items?page=9']);

    // Two overlapping resumes on a shared store: the first claims the entry before it reads it,
    // so the second gets nothing even while the entry is still there.
    $service->rememberPause(1, 'conv_a', [$approval]);
    $pauseId = Cache::get('ai:chat-approval-arguments:pause:'.hash('sha256', '1|conv_a'));
    Cache::add('ai:chat-approval-arguments:'.hash('sha256', "1|conv_a|{$pauseId}|call_1").':claimed', true);
    expect($take(1, 'conv_a', 'call_1', 'ImportRemoteJson', $stored))->toBeNull();

    $service->rememberPause(1, 'conv_a', [$approval]);
    $service->forget(1, 'conv_a', (string) $service->currentPause(1, 'conv_a'), 'call_1');
    expect($take(1, 'conv_a', 'call_1', 'ImportRemoteJson', $stored))->toBeNull();

    // Nothing is kept for an empty or repeated call id, a URL without a query, or a call that
    // lost another argument.
    $service->rememberPause(1, 'conv_a', [
        new PendingApproval('', 'ImportRemoteJson', $full),
        new PendingApproval('dup', 'ImportRemoteJson', $full),
        new PendingApproval('dup', 'ImportRemoteJson', [...$full, 'url' => 'https://example.com/items?page=9']),
        new PendingApproval('call_2', 'ImportRemoteJson', ['url' => 'https://example.com/items']),
        new PendingApproval('call_3', 'ImportRemoteJson', [...$full, 'password' => 'x']),
    ]);
    expect($take(1, 'conv_a', '', 'ImportRemoteJson', $stored))->toBeNull()
        ->and($take(1, 'conv_a', 'dup', 'ImportRemoteJson', $stored))->toBeNull()
        ->and($take(1, 'conv_a', 'call_2', 'ImportRemoteJson', ['url' => 'https://example.com/items']))->toBeNull()
        ->and($take(1, 'conv_a', 'call_3', 'ImportRemoteJson', $stored))->toBeNull();
});

test('an approved MCP import runs with its full URL kept encrypted on the pending row, once', function () {
    $actor = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanCreateCollections->value]);
    Http::fake(['https://example.com/*' => Http::response(['data' => [['id' => 1]]], 200)]);
    $url = 'https://example.com/items?page=2#all';
    config(['ai.mcp.write_requires_approval' => true]);

    $parked = asMcpApiKey($actor, fn (): AiToolExecutionResultData => app(AiToolExecutorService::class)->execute(
        'ImportRemoteJson', ['url' => $url, 'collection_name' => 'mcp-paged'], $actor, ['surface' => 'mcp'],
    ), $actor->roles()->sole());
    $pending = PendingToolCall::query()->where('uuid', $parked->pendingId)->firstOrFail();
    $raw = DB::table('pending_tool_calls')->where('id', $pending->id)->first();

    expect($pending->arguments)->toBe(['url' => 'https://example.com/items', 'collection_name' => 'mcp-paged', 'undeclared_arguments_removed' => true])
        ->and((string) $raw->execution_arguments)->not->toContain('page=2')
        ->and($pending->toArray())->not->toHaveKey('execution_arguments')
        ->and($pending->execution_arguments)->toBe(['url' => $url, 'collection_name' => 'mcp-paged']);

    $outcome = app(AiToolExecutorService::class)->approveAndExecute($pending, $actor);

    expect($outcome->status)->toBe('ok')
        ->and($pending->fresh()->execution_arguments)->toBeNull()
        ->and(Activity::query()->pluck('properties')->toJson())->not->toContain('page=2');
    Http::assertSent(fn (HttpRequest $request): bool => str_contains($request->url(), 'page=2'));
});

test('claiming an MCP approval detaches its kept arguments, and an unreadable copy runs nothing', function () {
    $actor = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanCreateCollections->value]);
    Http::fake();
    $approvals = app(AiToolApprovalService::class);
    $claimed = $approvals->createPending('ImportRemoteJson', ['url' => 'https://example.com/a?page=2'], actor: $actor);
    config(['ai.mcp.write_requires_approval' => true]);
    $parked = asMcpApiKey($actor, fn (): AiToolExecutionResultData => app(AiToolExecutorService::class)->execute(
        'ImportRemoteJson', ['url' => 'https://example.com/b?page=2', 'collection_name' => 'never'], $actor, ['surface' => 'mcp'],
    ), $actor->roles()->sole());
    $unreadable = PendingToolCall::query()->where('uuid', $parked->pendingId)->firstOrFail();
    DB::table('pending_tool_calls')->where('id', $unreadable->id)->update(['execution_arguments' => 'not-a-ciphertext']);

    // A worker interrupted right after the claim leaves no ciphertext on the approved row.
    $approvals->markApproved($claimed, $actor);
    $outcome = app(AiToolExecutorService::class)->approveAndExecute($unreadable, $actor);

    expect(DB::table('pending_tool_calls')->where('id', $claimed->id)->value('execution_arguments'))->toBeNull()
        ->and($outcome->status)->toBe('denied')
        ->and($unreadable->fresh()->status)->toBe(PendingToolCallStatusEnum::Failed)
        ->and(DB::table('pending_tool_calls')->where('id', $unreadable->id)->value('execution_arguments'))->toBeNull();
    Http::assertNothingSent();
});

test('a rejected or expired MCP approval drops its kept arguments', function () {
    $actor = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);
    $approvals = app(AiToolApprovalService::class);
    $rejected = $approvals->createPending('ImportRemoteJson', ['url' => 'https://example.com/a?page=2'], actor: $actor);
    $expired = $approvals->createPending('ImportRemoteJson', ['url' => 'https://example.com/b?page=2'], actor: $actor, expiresAt: Carbon::now()->subMinute());

    $approvals->reject($rejected, $actor);
    $approvals->expireOverdue();

    expect($rejected->fresh()->execution_arguments)->toBeNull()
        ->and($expired->fresh()->execution_arguments)->toBeNull();
});
