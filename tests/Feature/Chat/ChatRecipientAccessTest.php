<?php

declare(strict_types=1);

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionPermission;
use App\Models\Role;
use App\Models\User;
use App\Notifications\ItemChatNotification;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Collections\CollectionItemDataNormalizerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\PermissionRegistrar;

/**
 * Chat content reaches only users who can still read the thread: notification recipients
 * (collection subscribers, mentions) are re-checked against the item's read access on every
 * send, and the realtime chat channel closes with the can-show-chat permission (GHSA-xpwj-q693-pc5w).
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

function recipientAccessItem(Collection $collection, string $status): CollectionItem
{
    $item = $collection->items()->create([]);
    app(CollectionItemValuesWriterService::class)->sync(
        $item,
        $collection,
        app(CollectionItemDataNormalizerService::class)->normalize($collection, ['status' => $status], true),
    );

    return $item;
}

/**
 * A collection with a published and a draft item, an author who reads everything, and a user
 * whose Read grant is filtered to published items.
 *
 * @return array{author: User, collection: Collection, published: CollectionItem, draft: CollectionItem, filteredUser: User}
 */
function recipientAccessFixture(): array
{
    $author = grantCollectionPermissions(User::factory()->create(), [...allCollectionPermissions(), PermissionEnum::CanShowChat->value]);
    $collection = Collection::factory()->create();
    CollectionField::factory()->create(['collection_id' => $collection->id, 'name' => 'status', 'type' => FieldTypeEnum::String]);
    $published = recipientAccessItem($collection, 'published');
    $draft = recipientAccessItem($collection, 'draft');

    $role = Role::factory()->create(['name' => 'published-only-'.uniqid()]);
    $role->givePermissionTo(PermissionEnum::CanShowCollections->value);
    CollectionPermission::query()->create([
        'role_id' => $role->id,
        'collection_id' => $collection->id,
        'action' => CollectionPermissionActionEnum::Read->value,
        'allowed' => true,
        'rules' => ['fields' => [], 'item_filter' => ['logic' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'published']]]],
    ]);
    app(CollectionPermissionGuardService::class)->forget($role->id);
    $filteredUser = User::factory()->create(['is_active' => true]);
    $filteredUser->syncRoles([$role]);

    return ['author' => $author, 'collection' => $collection, 'published' => $published, 'draft' => $draft, 'filteredUser' => $filteredUser];
}

function revokeAllRoles(User $user): void
{
    $user->syncRoles([]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(EffectivePermissionResolverService::class)->forget();
}

test('a collection subscriber outside the item filter is not notified about that item thread', function (): void {
    Notification::fake();
    ['author' => $author, 'collection' => $collection, 'published' => $published, 'draft' => $draft, 'filteredUser' => $filteredUser] = recipientAccessFixture();

    $this->actingAs($filteredUser)
        ->putJson(route('collections.items.chat.notify', [$collection, $published]), ['notify' => true])
        ->assertOk();

    $this->actingAs($author)
        ->postJson(route('collections.items.chat.store', [$collection, $draft]), ['body' => 'draft only text'])
        ->assertCreated();

    Notification::assertNotSentTo($filteredUser, ItemChatNotification::class);

    $this->actingAs($author)
        ->postJson(route('collections.items.chat.store', [$collection, $published]), ['body' => 'published text'])
        ->assertCreated();

    Notification::assertSentTo($filteredUser, ItemChatNotification::class);
});

test('a collection subscriber whose access was revoked is not notified', function (): void {
    Notification::fake();
    ['author' => $author, 'collection' => $collection, 'published' => $published, 'filteredUser' => $filteredUser] = recipientAccessFixture();

    $this->actingAs($filteredUser)
        ->putJson(route('collections.items.chat.notify', [$collection, $published]), ['notify' => true])
        ->assertOk();

    revokeAllRoles($filteredUser);

    $this->actingAs($author)
        ->postJson(route('collections.items.chat.store', [$collection, $published]), ['body' => 'after revoke'])
        ->assertCreated();

    Notification::assertNotSentTo($filteredUser, ItemChatNotification::class);
});

test('a user outside the item filter cannot be mentioned on that item thread nor offered in autocomplete', function (): void {
    Notification::fake();
    ['author' => $author, 'collection' => $collection, 'published' => $published, 'draft' => $draft, 'filteredUser' => $filteredUser] = recipientAccessFixture();

    $this->actingAs($author)
        ->postJson(route('collections.items.chat.store', [$collection, $draft]), [
            'body' => '@[user:'.$filteredUser->id.'] draft only text',
            'mentioned_user_ids' => [$filteredUser->id],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('mentioned_user_ids');

    $mentionableIdsOn = fn (CollectionItem $item): array => $this->actingAs($author)
        ->getJson(route('collections.items.chat.mentions', [$collection, $item]).'?q='.urlencode($filteredUser->first_name))
        ->assertOk()
        ->collect('users')
        ->pluck('id')
        ->all();

    expect($mentionableIdsOn($draft))->not->toContain($filteredUser->id)
        ->and($mentionableIdsOn($published))->toContain($filteredUser->id);

    Notification::assertNotSentTo($filteredUser, ItemChatNotification::class);
});

test('the chat presence channel closes for a direct thread participant without can-show-chat', function (): void {
    $role = Role::factory()->create(['name' => 'chatter-'.uniqid()]);
    $role->givePermissionTo(PermissionEnum::CanShowChat->value, PermissionEnum::CanCreateDirectChats->value);
    [$creator, $peer, $outsider] = User::factory()->count(3)->create(['is_active' => true])->all();
    foreach ([$creator, $peer, $outsider] as $chatUser) {
        $chatUser->syncRoles([$role]);
    }

    $chatId = $this->actingAs($creator)
        ->postJson(route('chat.threads.store'), ['kind' => 'direct', 'user_ids' => [$peer->id]])
        ->assertCreated()
        ->json('chat.id');

    // Reverb only for the channel auth below: creating the thread must not broadcast for real.
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'key',
        'broadcasting.connections.reverb.secret' => 'secret',
        'broadcasting.connections.reverb.app_id' => 'app',
    ]);
    require base_path('routes/channels.php');

    $authorizeChannel = fn (User $user) => $this->actingAs($user)
        ->post('/broadcasting/auth', ['channel_name' => 'presence-chat.'.$chatId, 'socket_id' => '1234.5678']);

    $authorizeChannel($peer)->assertOk();
    $authorizeChannel($outsider)->assertForbidden();

    revokeAllRoles($peer);

    $authorizeChannel($peer)->assertForbidden();
});
