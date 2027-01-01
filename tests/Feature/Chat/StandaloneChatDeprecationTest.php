<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Http\Middleware\EmitBigintUserIdDeprecationHeadersMiddleware;
use App\Models\Chat;
use App\Models\ChatParticipant;
use App\Models\CollectionItem;
use App\Models\CollectionItemChatMessage;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Chat\StandaloneChatService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

/**
 * Two chat users who may start direct chats, already sharing one direct chat with a message.
 *
 * @return array{user: User, peer: User, chat: Chat}
 */
function standaloneChatPair(): array
{
    $permissions = [
        ...allCollectionPermissions(),
        PermissionEnum::CanShowChat->value,
        PermissionEnum::CanCreateDirectChats->value,
    ];
    $user = grantCollectionPermissions(User::factory()->create(), $permissions);
    $peer = grantCollectionPermissions(User::factory()->create(), $permissions);

    $chat = Chat::factory()->direct()->create(['created_by_user_id' => $user->id]);

    foreach ([$user, $peer] as $participant) {
        ChatParticipant::query()->create([
            'chat_id' => $chat->id,
            'user_id' => $participant->id,
            'source' => ChatParticipant::SOURCE_EXPLICIT,
        ]);
    }

    CollectionItemChatMessage::factory()->create([
        'chat_id' => $chat->id,
        'user_id' => $user->id,
        'body' => 'Kept before 2.0',
    ]);

    return compact('user', 'peer', 'chat');
}

test('with standalone chats off nobody can start or grow a direct chat, but existing ones stay readable', function () {
    config(['externa.chat.standalone' => false]);
    ['user' => $user, 'peer' => $peer, 'chat' => $chat] = standaloneChatPair();
    $outsider = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('chat.threads.store'), ['kind' => Chat::KIND_DIRECT, 'user_ids' => [$outsider->id]])
        ->assertForbidden();

    $this->actingAs($user)
        ->postJson(route('chat.participants.store', $chat), ['user_ids' => [$outsider->id]])
        ->assertForbidden();

    expect(Chat::query()->where('kind', Chat::KIND_DIRECT)->count())->toBe(1)
        ->and(ChatParticipant::query()->where('chat_id', $chat->id)->count())->toBe(2);

    $this->actingAs($peer)
        ->getJson(route('chat.messages.index', $chat))
        ->assertOk()
        ->assertSee('Kept before 2.0');

    $this->actingAs($peer)
        ->getJson(route('chat.threads.index', ['tab' => 'private']))
        ->assertOk()
        ->assertJsonPath('data.0.id', $chat->id)
        ->assertJsonPath('meta.can_create_direct', false);

    $this->actingAs($peer)
        ->getJson(route('chat.options.directory'))
        ->assertForbidden();

    $this->actingAs($peer)
        ->get(route('chat.show', $chat))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('isStandaloneChatEnabled', false)
            ->where('canCreateDirect', false));
});

test('with standalone chats off a new group member gains no direct chat, and leaving still removes access', function () {
    config(['externa.chat.standalone' => true]);
    ['user' => $user, 'chat' => $chat] = standaloneChatPair();
    $member = User::factory()->create();
    $newcomer = User::factory()->create();
    $group = UserGroup::factory()->create();
    $group->users()->sync([$member->id]);

    $this->actingAs($user)
        ->postJson(route('chat.participants.store', $chat), ['group_ids' => [$group->id]])
        ->assertOk();

    config(['externa.chat.standalone' => false]);

    $group->users()->sync([$member->id, $newcomer->id]);

    expect(ChatParticipant::query()->where('chat_id', $chat->id)->where('user_id', $newcomer->id)->exists())->toBeFalse()
        ->and(Gate::forUser($newcomer)->allows('view', $chat))->toBeFalse();

    $group->users()->sync([]);

    expect(ChatParticipant::query()->where('chat_id', $chat->id)->where('user_id', $member->id)->exists())->toBeFalse();
});

test('with standalone chats on direct chats can still be started and grown', function () {
    config(['externa.chat.standalone' => true]);
    ['user' => $user, 'chat' => $chat] = standaloneChatPair();
    $newcomer = grantCollectionPermissions(User::factory()->create(), [PermissionEnum::CanShowChat->value]);

    $this->actingAs($user)
        ->postJson(route('chat.participants.store', $chat), ['user_ids' => [$newcomer->id]])
        ->assertOk();

    $this->actingAs($user)
        ->get(route('chat.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('isStandaloneChatEnabled', true));
});

test('hub and direct chat responses carry deprecation headers, item threads do not', function () {
    ['user' => $user, 'chat' => $directChat] = standaloneChatPair();
    $itemChat = Chat::factory()->forItem(CollectionItem::factory()->create())->create(['created_by_user_id' => $user->id]);

    $deprecationHeaders = [
        'Deprecation' => '@'.EmitBigintUserIdDeprecationHeadersMiddleware::DEPRECATION_UNIX,
        'Sunset' => EmitBigintUserIdDeprecationHeadersMiddleware::sunsetHttpDate(),
    ];

    foreach ([route('chat.threads.index'), route('chat.messages.index', $directChat)] as $deprecatedUrl) {
        $response = $this->actingAs($user)->getJson($deprecatedUrl)->assertOk();

        foreach ($deprecationHeaders as $headerName => $headerValue) {
            $response->assertHeader($headerName, $headerValue);
        }

        $response->assertHeader('Link', '<https://docs.qiick.io/externa/upgrade#standalone-chat>; rel="deprecation"');
    }

    $this->actingAs($user)
        ->getJson(route('chat.messages.index', $itemChat))
        ->assertOk()
        ->assertHeaderMissing('Deprecation')
        ->assertHeaderMissing('Sunset');
});

test('without a config value the stored install default decides, and it is off when nothing is stored', function () {
    config(['externa.chat.standalone' => null]);

    expect(app(StandaloneChatService::class)->isEnabled())->toBeFalse();

    Setting::query()->create([
        'scope' => 'project',
        'scope_ref' => '',
        'group' => StandaloneChatService::SETTINGS_GROUP,
        'key' => StandaloneChatService::SETTINGS_KEY,
        'value' => true,
    ]);

    expect(app(StandaloneChatService::class)->isEnabled())->toBeTrue();

    config(['externa.chat.standalone' => false]);

    expect(app(StandaloneChatService::class)->isEnabled())->toBeFalse();
});

test('the 1.6 migration keeps standalone chats on only for installs that already have users', function () {
    $migration = require database_path('migrations/2026_12_02_100000_keep_standalone_chat_on_for_existing_installs.php');
    $storedValues = fn () => Setting::query()
        ->where('group', StandaloneChatService::SETTINGS_GROUP)
        ->where('key', StandaloneChatService::SETTINGS_KEY)
        ->pluck('value')
        ->all();

    $migration->up();

    expect($storedValues())->toBe([]);

    User::factory()->create();
    $migration->up();
    $migration->up();

    expect($storedValues())->toBe([true]);

    Setting::query()->where('group', StandaloneChatService::SETTINGS_GROUP)->sole()->update(['value' => false]);
    $migration->down();

    expect($storedValues())->toBe([false]);
});

test('externa:export-direct-chats writes every direct chat of a user, deleted messages included, and no item thread', function (string $identifierField) {
    ['user' => $user, 'peer' => $peer, 'chat' => $chat] = standaloneChatPair();
    CollectionItemChatMessage::factory()->create([
        'chat_id' => $chat->id,
        'user_id' => $peer->id,
        'body' => 'Deleted but kept',
    ])->delete();
    $itemChat = Chat::factory()->forItem(CollectionItem::factory()->create())->create(['created_by_user_id' => $user->id]);
    CollectionItemChatMessage::factory()->create(['chat_id' => $itemChat->id, 'user_id' => $user->id]);
    $strangerChat = Chat::factory()->direct()->create();

    $outputPath = storage_path('framework/testing/chat-export-'.uniqid().'.json');

    $this->artisan('externa:export-direct-chats', ['--user' => (string) $peer->getAttribute($identifierField), '--path' => $outputPath])->assertSuccessful();

    $export = json_decode(File::get($outputPath), true, flags: JSON_THROW_ON_ERROR);
    File::delete($outputPath);

    expect($export['scope'])->toBe(['user_id' => $peer->id])
        ->and(array_column($export['chats'], 'id'))->toBe([$chat->id])
        ->and(array_column($export['chats'][0]['messages'], 'body'))->toBe(['Kept before 2.0', 'Deleted but kept'])
        ->and($export['chats'][0]['messages'][1]['deleted_at'])->not->toBeNull()
        ->and(array_column(array_column($export['chats'][0]['participants'], 'user'), 'email'))->toEqualCanonicalizing([$user->email, $peer->email]);

    $this->artisan('externa:export-direct-chats', ['--all' => true, '--path' => $outputPath])->assertSuccessful();

    $export = json_decode(File::get($outputPath), true, flags: JSON_THROW_ON_ERROR);
    File::delete($outputPath);

    expect(array_column($export['chats'], 'id'))->toEqualCanonicalizing([$chat->id, $strangerChat->id]);
})->with(['email', 'id', 'public_id']);

test('externa:export-direct-chats needs exactly one scope and a known user', function () {
    $this->artisan('externa:export-direct-chats')->assertFailed();
    $this->artisan('externa:export-direct-chats', ['--all' => true, '--user' => '1'])->assertFailed();
    $this->artisan('externa:export-direct-chats', ['--user' => 'nobody@example.com'])->assertFailed();
});

test('direct chat export writes messages across multiple batches in id order', function (): void {
    ['user' => $user, 'peer' => $peer, 'chat' => $chat] = standaloneChatPair();
    $messages = CollectionItemChatMessage::factory()->count(101)->create([
        'chat_id' => $chat->id, 'user_id' => $peer->id,
    ]);
    $outputPath = storage_path('framework/testing/chat-export-'.uniqid().'.json');

    $this->artisan('externa:export-direct-chats', ['--user' => $user->public_id, '--path' => $outputPath])->assertSuccessful();

    $export = json_decode(File::get($outputPath), true, flags: JSON_THROW_ON_ERROR);
    File::delete($outputPath);

    expect(array_slice(array_column($export['chats'][0]['messages'], 'id'), 1))->toBe($messages->modelKeys());
});

test('externa:export-direct-chats rejects malformed public IDs without querying users', function (): void {
    $this->expectsDatabaseQueryCount(0);

    $this->artisan('externa:export-direct-chats', ['--user' => 'invalid-id'])
        ->expectsOutput('No user matches "invalid-id".')
        ->assertFailed();
});

test('externa:export-direct-chats writes an owner-only file, never overwrites one and leaves no temporary file', function () {
    standaloneChatPair();
    $exportDirectory = storage_path('framework/testing/chat-export-'.uniqid());
    $outputPath = $exportDirectory.'/export.json';

    $this->artisan('externa:export-direct-chats', ['--all' => true, '--path' => $outputPath])->assertSuccessful();

    expect(fileperms($outputPath) & 0777)->toBe(0600)
        ->and(fileperms($exportDirectory) & 0777)->toBe(0700);

    $firstExport = File::get($outputPath);

    $this->artisan('externa:export-direct-chats', ['--all' => true, '--path' => $outputPath])->assertFailed();

    expect(File::get($outputPath))->toBe($firstExport)
        ->and(File::files($exportDirectory))->toHaveCount(1);

    File::deleteDirectory($exportDirectory);
});
