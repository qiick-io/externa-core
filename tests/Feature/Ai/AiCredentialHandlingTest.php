<?php

declare(strict_types=1);

use App\Ai\Agents\AppAssistant;
use App\Ai\Tools\ManageUsers;
use App\Enums\PermissionEnum;
use App\Models\Activity;
use App\Models\User;
use App\Notifications\VerifyChangedEmailNotification;
use App\Services\Ai\AiToolApprovalService;
use App\Services\Ai\AiToolArgumentAllowlistService;
use Database\Seeders\PermissionSeeder;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Streaming\Events\ToolInputDelta;
use Laravel\Ai\Streaming\Events\ToolInputError;
use Laravel\Ai\Tools\Request;

const AI_CREDENTIAL_PASSWORD = 'harbour-lantern-copper';

beforeEach(function () {
    config(['ai.tools.destructive_enabled' => true]);
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

/** A conversation stored by an earlier release, whose ManageUsers call carried a password. */
function conversationWithPasswordCall(User $user, MessageStatus $status, bool $isAnswered): string
{
    $conversationId = (string) Str::uuid7();
    $user->conversations()->create(['id' => $conversationId, 'title' => 'Users']);
    $call = [
        'id' => 'call_1',
        'name' => 'ManageUsers',
        'arguments' => ['action' => 'create', 'email' => 'new.person@example.com', 'password' => AI_CREDENTIAL_PASSWORD],
        'approval_reason' => 'ManageUsers create needs approval.',
        ...$isAnswered ? ['result' => '{"ok": true}'] : [],
    ];

    ConversationMessage::query()->create([
        'id' => (string) Str::uuid7(),
        'conversation_id' => $conversationId,
        'participant_type' => $user->getMorphClass(),
        'participant_id' => $user->id,
        'agent' => AppAssistant::class,
        'role' => 'assistant',
        'content' => '',
        'attachments' => [],
        'steps' => [['content' => '', 'tool_calls' => [$call], 'reasoning' => '', 'replay_blocks' => [], 'provider_tool_calls' => []]],
        'usage' => [],
        'meta' => [],
        'status' => $status,
    ]);

    return $conversationId;
}

it('offers the model no password argument', function () {
    expect((new ManageUsers)->schema(new JsonSchemaTypeFactory))->not->toHaveKey('password');
});

function createUserThroughAi(string $email = 'ai.created@example.com'): array
{
    test()->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateUsers->value,
    ]));

    return json_decode((string) (new ManageUsers)->handle(new Request([
        'action' => 'create',
        'first_name' => 'Ai',
        'email' => $email,
    ])), true);
}

it('creates an unverified user without a password and sends only mailbox verification', function () {
    Notification::fake();

    $result = createUserThroughAi();
    $user = User::query()->where('email', 'ai.created@example.com')->sole();

    expect($result['ok'] ?? null)->toBeTrue()
        ->and($result['password_setup'] ?? '')->toContain('Forgot password')
        ->and($user->password)->toBeNull()
        ->and($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentOnDemand(VerifyChangedEmailNotification::class,
        fn ($notice, $channels, $notifiable) => $notifiable->routeNotificationFor('mail') === $user->email);
    Notification::assertCount(1);
});

it('stores a call without an undeclared argument and refuses it when the approval resumes it', function () {
    config(['ai.tools.write_enabled' => true, 'ai.tools.write_allow' => ['ManageUsers']]);
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanCreateUsers->value]);
    AppAssistant::fake([
        new ToolCall('call_create', 'ManageUsers', ['action' => 'create', 'first_name' => 'Ai', 'email' => 'invented@example.com', 'password' => AI_CREDENTIAL_PASSWORD]),
        'Created.',
    ]);
    $this->actingAs($user);

    $streamed = $this->post(route('ai.chat'), ['message' => 'Create a user'])->assertOk()->streamedContent();
    $conversationId = (string) Conversation::query()->value('id');

    expect($streamed)->not->toContain(AI_CREDENTIAL_PASSWORD)
        ->and($streamed)->toContain('"type":"tool_call"')
        ->and($streamed)->toContain('"type":"tool_approval_request"')
        ->and($streamed)->toContain('invented@example.com');
    expect(DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->pluck('steps')->implode(''))
        ->not->toContain(AI_CREDENTIAL_PASSWORD);

    $this->confirmSensitiveRequests();
    $this->post(route('ai.chat'), ['conversation_id' => $conversationId, 'approvals' => [['id' => 'call_create', 'approved' => true]]])
        ->assertOk()->streamedContent();

    expect(User::query()->where('email', 'invented@example.com')->exists())->toBeFalse()
        ->and(DB::table('agent_conversation_messages')->pluck('steps')->implode(''))->toContain('This tool does not accept')
        ->and(DB::table('agent_conversation_messages')->pluck('steps')->implode(''))->not->toContain(AI_CREDENTIAL_PASSWORD);
});

it('replays a row stored by an earlier release without its undeclared arguments or raw provider blocks', function () {
    $user = User::factory()->create();
    $conversationId = conversationWithPasswordCall($user, MessageStatus::Completed, isAnswered: true);
    $steps = json_decode((string) DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->value('steps'), true);
    $steps[0]['replay_blocks'] = [['type' => 'tool_use', 'input' => ['password' => AI_CREDENTIAL_PASSWORD]]];
    DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->update(['steps' => json_encode($steps)]);

    $replayed = app(ConversationStore::class)->getLatestConversationMessages($conversationId, 10);

    expect(serialize($replayed))->not->toContain(AI_CREDENTIAL_PASSWORD)
        ->and(serialize($replayed))->toContain('new.person@example.com');
});

it('refuses a password on create and update without writing anything', function (string $action) {
    $this->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateUsers->value,
        PermissionEnum::CanEditUsers->value,
    ]));
    $user = User::factory()->create();
    $before = $user->password;

    $result = (string) (new ManageUsers)->handle(new Request([
        'action' => $action,
        'user_id' => $user->id,
        'first_name' => 'Ai',
        'email' => 'ai.refused@example.com',
        'password' => AI_CREDENTIAL_PASSWORD,
    ]));

    expect($result)->toBe('Error: This tool does not accept: password. Nothing was changed.')
        ->and(User::withTrashed()->where('email', 'ai.refused@example.com')->exists())->toBeFalse()
        ->and($user->refresh()->password)->toBe($before);
})->with(['create', 'update']);

it('never returns a password argument stored by an earlier release to the chat', function (MessageStatus $status, bool $isAnswered, string $path) {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);
    $conversationId = conversationWithPasswordCall($user, $status, $isAnswered);

    $response = $this->actingAs($user)->getJson(route('ai.conversations.show', $conversationId))->assertOk();

    expect($response->json($path))->not->toHaveKey('password')
        ->and($response->json("{$path}.email"))->toBe('new.person@example.com')
        ->and($response->getContent())->not->toContain(AI_CREDENTIAL_PASSWORD);
})->with([
    'awaiting approval' => [MessageStatus::Paused, false, 'messages.0.pending_approvals.0.arguments'],
    'answered' => [MessageStatus::Completed, true, 'messages.0.steps.0.tools.0.arguments'],
]);

it('rolls back a created user when the role list is rejected', function () {
    Notification::fake();
    $this->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateUsers->value,
    ]));

    $result = (string) (new ManageUsers)->handle(new Request([
        'action' => 'create',
        'first_name' => 'Ai',
        'email' => 'rolled.back@example.com',
        'role_names_json' => ['no-such-role'],
    ]));

    expect($result)->toBe('Error: One or more role names are invalid.')
        ->and(User::withTrashed()->where('email', 'rolled.back@example.com')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('keeps the old name when an update is rejected for its role list', function () {
    $this->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanEditUsers->value,
    ]));
    $user = User::factory()->create(['first_name' => 'Before']);

    $result = (string) (new ManageUsers)->handle(new Request([
        'action' => 'update',
        'user_id' => $user->id,
        'first_name' => 'After',
        'role_names_json' => ['no-such-role'],
    ]));

    expect($result)->toBe('Error: One or more role names are invalid.')
        ->and($user->refresh()->first_name)->toBe('Before');
});

it('streams no raw tool input, which cannot be allowlisted', function () {
    $allowlist = app(AiToolArgumentAllowlistService::class);
    $raw = '{"action":"create","password":"'.AI_CREDENTIAL_PASSWORD.'"}';

    expect($allowlist->streamPayload(new ToolInputDelta('event_1', 'call_1', $raw, 1)))->toBeNull()
        ->and($allowlist->streamPayload(new ToolInputError('event_2', 'call_1', 'ManageUsers', $raw, 'Invalid JSON', 1)))
        ->not->toContain(AI_CREDENTIAL_PASSWORD)->toContain('Invalid JSON');
});

it('replaces malformed and credential-bearing values before a parked call is stored, streamed or replayed', function () {
    config(['ai.tools.write_enabled' => true, 'ai.tools.write_allow' => ['ImportRemoteJson']]);
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanCreateCollections->value]);
    AppAssistant::fake([
        new ToolCall('call_import', 'ImportRemoteJson', [
            // User info, an innocently named query parameter and a fragment: none needs to be recognised.
            'url' => 'https://importer:'.AI_CREDENTIAL_PASSWORD.'@example.com:8443/items?opaque='.AI_CREDENTIAL_PASSWORD.'#'.AI_CREDENTIAL_PASSWORD,
            'collection_name' => ['password' => AI_CREDENTIAL_PASSWORD],
            'limit' => '25',
        ]),
        'Imported.',
    ]);
    $this->actingAs($user);

    $streamed = $this->post(route('ai.chat'), ['message' => 'Import it'])->assertOk()->streamedContent();
    $conversationId = (string) Conversation::query()->value('id');
    $steps = json_decode((string) DB::table('agent_conversation_messages')->where('role', 'assistant')->value('steps'), true);
    $replayed = app(ConversationStore::class)->getLatestConversationMessages($conversationId, 10);

    expect($streamed)->not->toContain(AI_CREDENTIAL_PASSWORD)
        ->and($steps[0]['tool_calls'][0]['arguments'])->toBe(['url' => 'https://example.com:8443/items', 'limit' => '25', 'undeclared_arguments_removed' => true])
        ->and(serialize($replayed))->not->toContain(AI_CREDENTIAL_PASSWORD)
        // The chat approval listener audits the request: only declared, well-formed values.
        ->and(Activity::query()->where('event', 'ai_tool')->pluck('properties')->toJson())->toContain('pending_approval')->not->toContain(AI_CREDENTIAL_PASSWORD);
});

it('keeps only well-formed declared values when an MCP call is parked for approval', function () {
    $pending = app(AiToolApprovalService::class)->createPending('ManageCollections', [
        'action' => 'reorder_fields',
        'field_ids' => [3, ['token' => AI_CREDENTIAL_PASSWORD]],
        'collection_id' => 7,
    ]);

    expect($pending->fresh()->arguments)->toBe(['action' => 'reorder_fields', 'collection_id' => 7, 'undeclared_arguments_removed' => true]);
});

it('recognises credentials in a URL query whatever its form, failing closed on unparsable input', function (string $url, bool $hasCredentials) {
    expect(app(AiToolArgumentAllowlistService::class)->hasCredentials($url))->toBe($hasCredentials);
})->with([
    'plain' => ['https://example.com/items?page=2&author=5&filter[status]=published', false],
    'hyphenated api-key' => ['https://example.com/items?api-key=x', true],
    'bracketed name' => ['https://example.com/items?auth[token]=x', true],
    'percent-encoded name' => ['https://example.com/items?access%5Ftoken=x', true],
    'mixed case' => ['https://example.com/items?Access_Token=x', true],
    'user info' => ['https://u:p@example.com/items', true],
    'unparsable' => ['http:///example.com?token=x', true],
    'too many parameters' => ['https://example.com/items?'.implode('&', array_map(fn (int $i): string => "p{$i}=1", range(1, 101))), true],
    'odd brackets' => ['https://example.com/items?a[=b&c]]=d', false],
    'dot read as underscore by PHP' => ['https://example.com/items?api.key=x', true],
    'space read as underscore by PHP' => ['https://example.com/items?api+key=x', true],
    'decoded leading spaces dropped by PHP' => ['https://example.com/items?%20%20key=x', true],
    'fragment' => ['https://example.com/items#access_token=x', true],
    'harmless fragment' => ['https://example.com/items#section-2', false],
    'name cut by PHP at a NUL byte' => ['https://example.com/items?key%00x=1', true],
    'fragment route prefix' => ['https://example.com/items#/callback?access_token=x', true],
    'fragment leading query delimiter' => ['https://example.com/items#?token=x', true],
    'exactly the parameter cap' => ['https://example.com/items?'.implode('&', array_map(fn (int $i): string => "p{$i}=1", range(1, 100))), false],
]);
