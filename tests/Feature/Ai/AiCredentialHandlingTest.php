<?php

declare(strict_types=1);

use App\Ai\Agents\AppAssistant;
use App\Ai\Storage\CredentialRedactingConversationStore;
use App\Ai\Tools\ManageUsers;
use App\Enums\PermissionEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\ConversationStore;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\Request;

const AI_CREDENTIAL_PASSWORD = 'harbour-lantern-copper';

beforeEach(function () {
    config(['ai.tools.destructive_enabled' => true]);
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

/** A conversation whose assistant turn holds one ManageUsers call carrying a password. */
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

function storedPasswordArgument(string $conversationId): mixed
{
    $steps = json_decode((string) DB::table('agent_conversation_messages')->where('conversation_id', $conversationId)->value('steps'), true);

    return $steps[0]['tool_calls'][0]['arguments']['password'] ?? null;
}

it('uses the credential-redacting conversation store', function () {
    expect(app(ConversationStore::class))->toBeInstanceOf(CredentialRedactingConversationStore::class);
});

it('keeps a pending call intact for the approved run and redacts it once answered', function () {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);
    $conversationId = conversationWithPasswordCall($user, MessageStatus::Paused, isAnswered: false);

    expect(storedPasswordArgument($conversationId))->toBe(AI_CREDENTIAL_PASSWORD);

    app(ConversationStore::class)->storeApprovalResults($conversationId, [
        new ToolResult('call_1', 'ManageUsers', ['action' => 'create', 'password' => AI_CREDENTIAL_PASSWORD], '{"ok": true}'),
    ]);

    expect(storedPasswordArgument($conversationId))->toBe('[redacted]');
});

it('never returns a stored password argument to the chat', function (MessageStatus $status, bool $isAnswered, string $path) {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);
    $conversationId = conversationWithPasswordCall($user, $status, $isAnswered);

    $response = $this->actingAs($user)->getJson(route('ai.conversations.show', $conversationId))->assertOk();

    expect($response->json("{$path}.password"))->toBe('[redacted]')
        ->and($response->json("{$path}.email"))->toBe('new.person@example.com')
        ->and($response->getContent())->not->toContain(AI_CREDENTIAL_PASSWORD);
})->with([
    'awaiting approval' => [MessageStatus::Paused, false, 'messages.0.pending_approvals.0.arguments'],
    'answered before redaction existed' => [MessageStatus::Completed, true, 'messages.0.steps.0.tools.0.arguments'],
]);

it('rolls back a created user when the role list is rejected', function () {
    $this->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanCreateUsers->value,
    ]));

    $result = (string) (new ManageUsers)->handle(new Request([
        'action' => 'create',
        'first_name' => 'Ai',
        'email' => 'rolled.back@example.com',
        'password' => AI_CREDENTIAL_PASSWORD,
        'role_names_json' => ['no-such-role'],
    ]));

    expect($result)->toBe('Error: One or more role names are invalid.')
        ->and(User::withTrashed()->where('email', 'rolled.back@example.com')->exists())->toBeFalse();
});

it('keeps the old password when an update is rejected for its role list', function () {
    $this->actingAs(grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanEditUsers->value,
    ]));
    $user = User::factory()->create();
    $before = $user->password;

    $result = (string) (new ManageUsers)->handle(new Request([
        'action' => 'update',
        'user_id' => $user->id,
        'password' => AI_CREDENTIAL_PASSWORD,
        'role_names_json' => ['no-such-role'],
    ]));

    expect($result)->toBe('Error: One or more role names are invalid.')
        ->and($user->refresh()->password)->toBe($before)
        ->and(Hash::check(AI_CREDENTIAL_PASSWORD, $user->password))->toBeFalse();
});
