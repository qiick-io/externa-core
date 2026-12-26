<?php

declare(strict_types=1);

use App\Ai\Agents\AppAssistant;
use App\Ai\Tools\ImportCollectionCsv;
use App\Ai\Tools\ImportRemoteJson;
use App\Ai\Tools\ManageAiSyncSources;
use App\Ai\Tools\ManageCollectionItems;
use App\Ai\Tools\ManageCollections;
use App\Ai\Tools\ManageFiles;
use App\Ai\Tools\ManageGroups;
use App\Ai\Tools\ManageRoles;
use App\Ai\Tools\ManageUsers;
use App\Ai\Tools\RollbackLastAiTurn;
use App\Enums\FileTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\File;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;

beforeEach(function () {
    // These tests exercise destructive and security actions, off by default since #766.
    config(['ai.tools.destructive_enabled' => true]);

    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

/**
 * Recreate the pre-1.0 (laravel/ai 0.7) conversation tables with user_id + tool_calls/tool_results.
 */
function createLegacyAgentConversationTables(): void
{
    Schema::dropIfExists('agent_conversation_messages');
    Schema::dropIfExists('agent_conversations');

    Schema::create('agent_conversations', function (Blueprint $table) {
        $table->string('id', 36)->primary();
        $table->foreignId('user_id')->nullable();
        $table->string('title');
        $table->timestamp('pinned_at')->nullable();
        $table->timestamps();

        $table->index(['user_id', 'updated_at']);
        $table->index(['user_id', 'pinned_at']);
    });

    Schema::create('agent_conversation_messages', function (Blueprint $table) {
        $table->string('id', 36)->primary();
        $table->string('conversation_id', 36)->index();
        $table->foreignId('user_id')->nullable();
        $table->string('agent');
        $table->string('role', 25);
        $table->text('content');
        $table->text('attachments');
        $table->text('tool_calls');
        $table->text('tool_results');
        $table->text('usage');
        $table->text('meta');
        $table->timestamps();

        $table->index(['conversation_id', 'user_id', 'updated_at'], 'conversation_index');
        $table->index(['user_id']);
    });
}

function laravelAiUpgradeMigration(): object
{
    return require database_path('migrations/2026_09_23_000001_upgrade_agent_conversations_for_laravel_ai_1_0.php');
}

test('upgrade migration converts legacy user_id and tool columns to participant and steps', function () {
    $user = User::factory()->create();
    createLegacyAgentConversationTables();

    $conversationId = (string) Str::uuid7();
    $userMessageId = (string) Str::uuid7();
    $assistantMessageId = (string) Str::uuid7();

    DB::table('agent_conversations')->insert([
        'id' => $conversationId,
        'user_id' => $user->id,
        'title' => 'Legacy chat',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $base = [
        'conversation_id' => $conversationId,
        'user_id' => $user->id,
        'agent' => AppAssistant::class,
        'attachments' => '[]',
        'usage' => '[]',
        'created_at' => now(),
        'updated_at' => now(),
    ];

    DB::table('agent_conversation_messages')->insert([
        ...$base,
        'id' => $userMessageId,
        'role' => 'user',
        'content' => 'Create a collection',
        'tool_calls' => '[]',
        'tool_results' => '[]',
        'meta' => '[]',
    ]);
    DB::table('agent_conversation_messages')->insert([
        ...$base,
        'id' => $assistantMessageId,
        'role' => 'assistant',
        'content' => 'Created.',
        'tool_calls' => json_encode([['id' => 'call_1', 'name' => 'ManageCollections', 'arguments' => ['action' => 'create']]]),
        'tool_results' => json_encode([['id' => 'call_1', 'name' => 'ManageCollections', 'arguments' => ['action' => 'create'], 'result' => '{"ok":true}']]),
        'meta' => json_encode(['provider' => 'local', 'reasoning' => 'thinking']),
    ]);

    laravelAiUpgradeMigration()->up();

    expect(Schema::hasColumns('agent_conversations', ['participant_type', 'participant_id', 'pinned_at']))->toBeTrue()
        ->and(Schema::hasColumn('agent_conversations', 'user_id'))->toBeFalse()
        ->and(Schema::hasColumns('agent_conversation_messages', ['participant_type', 'participant_id', 'steps', 'status']))->toBeTrue()
        ->and(Schema::hasColumn('agent_conversation_messages', 'tool_calls'))->toBeFalse()
        ->and(Schema::hasColumn('agent_conversation_messages', 'tool_results'))->toBeFalse()
        ->and(Schema::hasIndex('agent_conversation_messages', ['participant_type', 'participant_id', 'agent']))->toBeTrue();

    expect($user->conversations()->pluck('id')->all())->toBe([$conversationId]);

    $assistant = ConversationMessage::query()->findOrFail($assistantMessageId);

    expect($assistant->status)->toBe(MessageStatus::Completed)
        ->and($assistant->participant_type)->toBe($user->getMorphClass())
        ->and($assistant->steps)->toHaveCount(2)
        ->and($assistant->steps[1]['content'])->toBe('Created.')
        ->and($assistant->steps[1]['reasoning'])->toBe('thinking')
        ->and($assistant->tool_calls[0]['id'])->toBe('call_1')
        ->and($assistant->tool_results[0]['result'])->toBe('{"ok":true}')
        ->and($assistant->meta)->not->toHaveKey('reasoning');

    expect(ConversationMessage::query()->findOrFail($userMessageId)->steps)->toBe([]);

    // Running again on the 1.0 schema is a no-op.
    laravelAiUpgradeMigration()->up();

    expect(ConversationMessage::query()->count())->toBe(2);
});

test('upgrade migration is a no-op on the fresh 1.0 schema and reversible', function () {
    laravelAiUpgradeMigration()->up();

    expect(Schema::hasColumn('agent_conversations', 'user_id'))->toBeFalse()
        ->and(Schema::hasColumn('agent_conversation_messages', 'steps'))->toBeTrue();

    $user = User::factory()->create();
    $conversationId = (string) Str::uuid7();

    $user->conversations()->create(['id' => $conversationId, 'title' => 'Reversible']);

    ConversationMessage::query()->create([
        'id' => (string) Str::uuid7(),
        'conversation_id' => $conversationId,
        'participant_type' => $user->getMorphClass(),
        'participant_id' => $user->id,
        'agent' => AppAssistant::class,
        'role' => 'assistant',
        'content' => '',
        'attachments' => [],
        'steps' => [[
            'content' => '',
            'tool_calls' => [['id' => 'call_9', 'name' => 'ManageFiles', 'arguments' => ['action' => 'list'], 'result' => '{"ok":true}']],
            'reasoning' => '',
            'replay_blocks' => [],
            'provider_tool_calls' => [],
        ]],
        'usage' => [],
        'meta' => [],
        'status' => MessageStatus::Completed,
    ]);

    laravelAiUpgradeMigration()->down();

    $row = DB::table('agent_conversation_messages')->first();

    expect(Schema::hasColumn('agent_conversations', 'user_id'))->toBeTrue()
        ->and(Schema::hasColumn('agent_conversation_messages', 'steps'))->toBeFalse()
        ->and((int) $row->user_id)->toBe($user->id)
        ->and(json_decode($row->tool_calls, true)[0])->not->toHaveKey('result')
        ->and(json_decode($row->tool_results, true)[0]['result'])->toBe('{"ok":true}');
});

test('write and destructive tool actions require approval while reads run straight through', function (Approvable $tool, string $mutating, string $safe) {
    expect($tool->shouldRequestApproval(new Request(['action' => $mutating])))->toBeInstanceOf(Approval::class)
        ->and($tool->shouldRequestApproval(new Request(['action' => $mutating]))->reason)->toContain($mutating)
        ->and($tool->shouldRequestApproval(new Request(['action' => $safe])))->toBeNull();
})->with([
    'collections delete' => [fn () => new ManageCollections, 'delete', 'list'],
    'collections create_field' => [fn () => new ManageCollections, 'create_field', 'list'],
    'items bulk_delete' => [fn () => new ManageCollectionItems, 'bulk_delete', 'list'],
    'items create' => [fn () => new ManageCollectionItems, 'create', 'get'],
    'files force_delete' => [fn () => new ManageFiles, 'force_delete', 'list'],
    'files move' => [fn () => new ManageFiles, 'move', 'search'],
    'users delete' => [fn () => new ManageUsers, 'delete', 'list'],
    'users restore' => [fn () => new ManageUsers, 'restore', 'get'],
    'roles delete' => [fn () => new ManageRoles, 'delete', 'list_permissions'],
    'roles create' => [fn () => new ManageRoles, 'create', 'list'],
    'groups force_delete' => [fn () => new ManageGroups, 'force_delete', 'list'],
    'groups update' => [fn () => new ManageGroups, 'update', 'get'],
    'sync sources delete' => [fn () => new ManageAiSyncSources, 'delete', 'list'],
    'sync sources create' => [fn () => new ManageAiSyncSources, 'create', 'list'],
]);

test('import write tools always require approval', function (Approvable $tool) {
    expect($tool->shouldRequestApproval(new Request([])))->toBeInstanceOf(Approval::class);
})->with([
    'csv' => [fn () => new ImportCollectionCsv],
    'remote' => [fn () => new ImportRemoteJson],
]);

test('rollback last ai turn always requires approval', function () {
    expect((new RollbackLastAiTurn)->shouldRequestApproval(new Request(['conversation_id' => 'x'])))
        ->toBeInstanceOf(Approval::class);
});

test('destructive tool call pauses the chat stream and exposes pending approvals', function () {
    config([
        'ai.tools.write_enabled' => true,
        'ai.tools.write_allow' => ['ManageFiles'],
    ]);

    $user = grantAiPermissions(User::factory()->create(), [
        PermissionEnum::CanUseAi->value,
        PermissionEnum::CanShowFiles->value,
        PermissionEnum::CanDeleteFiles->value,
    ]);
    $file = File::query()->create([
        'name' => 'keep-me.txt',
        'type' => FileTypeEnum::File,
        'path' => 'files/keep-me.txt',
        'mime_type' => 'text/plain',
        'size' => 4,
    ]);

    AppAssistant::fake([
        new ToolCall('call_delete', 'ManageFiles', ['action' => 'delete', 'file_id' => $file->id]),
        'Deleted.',
    ]);

    $this->actingAs($user);

    $content = $this->post(route('ai.chat'), ['message' => 'Delete keep-me.txt'])
        ->assertOk()
        ->streamedContent();

    expect($content)->toContain('"type":"tool_approval_request"')
        ->and($content)->toContain('call_delete')
        ->and($content)->toContain('data: [DONE]');

    expect(File::query()->whereKey($file->id)->exists())->toBeTrue();

    $conversation = Conversation::query()->firstOrFail();
    $paused = ConversationMessage::query()
        ->where('conversation_id', $conversation->id)
        ->where('role', 'assistant')
        ->firstOrFail();

    expect($paused->status)->toBe(MessageStatus::Paused);

    $this->getJson(route('ai.conversations.show', $conversation->id))
        ->assertOk()
        ->assertJsonPath('messages.1.pending_approvals.0.id', 'call_delete')
        ->assertJsonPath('messages.1.pending_approvals.0.tool', 'ManageFiles')
        ->assertJsonPath('messages.1.content', 'Waiting for your approval.');

    $this->get(route('ai.show', $conversation->id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('ai/index')
            ->where('messages.1.pending_approvals.0.id', 'call_delete'));

    $this->postJson(route('ai.chat'), [
        'conversation_id' => $conversation->id,
        'approvals' => [['id' => 'call_unknown', 'approved' => true]],
    ])->assertUnprocessable();

    $resume = $this->post(route('ai.chat'), [
        'conversation_id' => $conversation->id,
        'approvals' => [['id' => 'call_delete', 'approved' => false]],
    ]);

    $resume->assertOk();
    expect($resume->streamedContent())->toContain('data: [DONE]');
});

test('paused turn the user moved past no longer offers approval', function () {
    $user = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);
    $conversationId = (string) Str::uuid7();

    $user->conversations()->create(['id' => $conversationId, 'title' => 'Moved on']);

    $base = [
        'conversation_id' => $conversationId,
        'participant_type' => $user->getMorphClass(),
        'participant_id' => $user->id,
        'agent' => AppAssistant::class,
        'attachments' => [],
        'usage' => [],
        'meta' => [],
    ];

    ConversationMessage::query()->create([
        ...$base,
        'id' => (string) Str::uuid7(),
        'role' => 'assistant',
        'content' => '',
        'steps' => [[
            'content' => '',
            'tool_calls' => [['id' => 'call_old', 'name' => 'ManageUsers', 'arguments' => ['action' => 'delete'], 'approval_reason' => 'ManageUsers delete deletes data.']],
            'reasoning' => '',
            'replay_blocks' => [],
            'provider_tool_calls' => [],
        ]],
        'status' => MessageStatus::Paused,
        'created_at' => now()->subMinute(),
    ]);
    ConversationMessage::query()->create([
        ...$base,
        'id' => (string) Str::uuid7(),
        'role' => 'user',
        'content' => 'Never mind',
        'steps' => [],
        'status' => MessageStatus::Completed,
    ]);

    $this->actingAs($user)
        ->getJson(route('ai.conversations.show', $conversationId))
        ->assertOk()
        ->assertJsonPath('messages.0.pending_approvals', [])
        ->assertJsonPath('messages.0.content', 'Not run: ManageUsers was not approved.');

    $this->postJson(route('ai.chat'), [
        'conversation_id' => $conversationId,
        'approvals' => [['id' => 'call_old', 'approved' => true]],
    ])->assertUnprocessable();
});

test('a security tool change needs browser identity confirmation before approval', function (string $tool, bool $isApproved): void {
    config(['ai.tools.write_enabled' => true, 'ai.tools.write_allow' => [$tool]]);

    [$target, $targetField, $nameField, $permission] = match ($tool) {
        'ManageUsers' => [User::factory()->create(), 'user_id', 'first_name', PermissionEnum::CanEditUsers],
        'ManageGroups' => [UserGroup::factory()->create(), 'group_id', 'name', PermissionEnum::CanEditGroups],
        'ManageRoles' => [Role::factory()->create(), 'role_id', 'name', PermissionEnum::CanEditRoles],
    };
    $actor = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value, $permission->value]);
    $originalName = $target->getAttribute($nameField);

    AppAssistant::fake([
        new ToolCall('call_update', $tool, ['action' => 'update', $targetField => $target->id, $nameField => 'Updated']),
        'Done.',
    ]);

    $this->actingAs($actor)->withSession([Auth::guard('web')->getName() => $actor->id]);
    expect($this->post(route('ai.chat'), ['message' => 'Update the name.'])->assertOk()->streamedContent())
        ->toContain('tool_approval_request');

    $payload = [
        'conversation_id' => Conversation::query()->sole()->id,
        'approvals' => [['id' => 'call_update', 'approved' => true]],
    ];
    $challenge = $this->postJson(route('ai.chat'), $payload)
        ->assertStatus(423)
        ->assertJsonPath('code', 'identity_confirmation_required');
    expect($target->refresh()->getAttribute($nameField))->toBe($originalName);

    if ($isApproved) {
        $cookie = $challenge->getCookie(config()->string('session.cookie'), false);
        $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        $attempt = $this->postJson(route('access.step-up.begin'), [
            'context' => $challenge->json('context'),
            'method' => 'password',
        ])->assertOk()->json('attempt');
        $proof = $this->postJson(route('access.step-up.verify'), [
            'attempt' => $attempt,
            'password' => 'password',
        ])->assertOk()->json('proof');
        $this->withHeader('X-Identity-Confirmation', $proof);
    }

    $payload['approvals'][0]['approved'] = $isApproved;
    expect($this->postJson(route('ai.chat'), $payload)->assertOk()->streamedContent())->toContain('data: [DONE]');
    expect($target->refresh()->getAttribute($nameField))->toBe($isApproved ? 'Updated' : $originalName);
})->with([
    'confirm a user change' => ['ManageUsers', true],
    'refuse a user change' => ['ManageUsers', false],
    'confirm a group change' => ['ManageGroups', true],
    'refuse a group change' => ['ManageGroups', false],
    'confirm a role change' => ['ManageRoles', true],
    'refuse a role change' => ['ManageRoles', false],
]);

test('approval resume is rejected for foreign conversations', function () {
    $owner = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);
    $intruder = grantAiPermissions(User::factory()->create(), [PermissionEnum::CanUseAi->value]);
    $conversationId = (string) Str::uuid7();

    $owner->conversations()->create(['id' => $conversationId, 'title' => 'Private']);

    $this->actingAs($intruder)
        ->postJson(route('ai.chat'), [
            'conversation_id' => $conversationId,
            'approvals' => [['id' => 'call_1', 'approved' => true]],
        ])
        ->assertNotFound();
});
