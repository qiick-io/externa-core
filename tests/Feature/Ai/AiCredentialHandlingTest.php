<?php

declare(strict_types=1);

use App\Ai\Agents\AppAssistant;
use App\Ai\Tools\ManageUsers;
use App\Enums\PermissionEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Responses\Data\ToolCall;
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

it('creates a user without a password and emails a link through a delivering mailer', function () {
    Notification::fake();
    config(['mail.default' => 'smtp']);

    $result = createUserThroughAi();

    $user = User::query()->where('email', 'ai.created@example.com')->firstOrFail();
    expect($result['ok'] ?? null)->toBeTrue()
        ->and($result['password_setup_email_sent'] ?? null)->toBeTrue()
        ->and($user->password)->toBeNull();
    Notification::assertSentTo($user, ResetPassword::class);
});

it('sends no reset link through a mailer that only logs or keeps it, and says so', function (string $mailer) {
    Notification::fake();
    config(['mail.default' => $mailer]);

    $result = createUserThroughAi();

    expect($result['ok'] ?? null)->toBeTrue()
        ->and($result['password_setup_email_sent'] ?? null)->toBeFalse()
        ->and($result['password_setup'] ?? '')->toContain('no email was sent');
    Notification::assertNothingSent();
})->with(['log', 'array', 'failover']);

it('keeps the created user and reports no email when sending fails', function () {
    config(['mail.default' => 'smtp']);
    Password::shouldReceive('broker')->andThrow(new RuntimeException('Connection refused'));

    $result = createUserThroughAi();

    expect($result['ok'] ?? null)->toBeTrue()
        ->and($result['password_setup_email_sent'] ?? null)->toBeFalse()
        ->and(User::query()->where('email', 'ai.created@example.com')->exists())->toBeTrue();
});

it('drops an argument the tool does not declare before storing, approving or replaying a call', function () {
    Notification::fake();
    config(['ai.tools.write_enabled' => true, 'ai.tools.write_allow' => ['ManageUsers'], 'mail.default' => 'smtp']);
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, PermissionEnum::CanCreateUsers->value]);
    AppAssistant::fake([
        new ToolCall('call_create', 'ManageUsers', ['action' => 'create', 'first_name' => 'Ai', 'email' => 'invented@example.com', 'password' => AI_CREDENTIAL_PASSWORD]),
        'Created.',
    ]);
    $this->actingAs($user);

    $this->post(route('ai.chat'), ['message' => 'Create a user'])->assertOk()->streamedContent();
    $conversationId = (string) Conversation::query()->value('id');

    expect(DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->pluck('steps')->implode(''))
        ->not->toContain(AI_CREDENTIAL_PASSWORD);

    $this->post(route('ai.chat'), ['conversation_id' => $conversationId, 'approvals' => [['id' => 'call_create', 'approved' => true]]])
        ->assertOk()->streamedContent();

    expect(User::query()->where('email', 'invented@example.com')->exists())->toBeTrue()
        ->and(User::query()->where('email', 'invented@example.com')->value('password'))->toBeNull()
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

    expect($result)->toStartWith('Error: This tool cannot set passwords.')
        ->and(User::withTrashed()->where('email', 'ai.refused@example.com')->exists())->toBeFalse()
        ->and($user->refresh()->password)->toBe($before);
})->with(['create', 'update']);

it('never returns a password argument stored by an earlier release to the chat', function (MessageStatus $status, bool $isAnswered, string $path) {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);
    $conversationId = conversationWithPasswordCall($user, $status, $isAnswered);

    $response = $this->actingAs($user)->getJson(route('ai.conversations.show', $conversationId))->assertOk();

    expect($response->json("{$path}.password"))->toBe('[redacted]')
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
