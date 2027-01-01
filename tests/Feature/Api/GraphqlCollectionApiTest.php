<?php

declare(strict_types=1);

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionPermission;
use App\Models\Role;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Collections\CollectionItemDataNormalizerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
});

test('graphql items query respects collection permissions', function () {
    $collection = Collection::query()->create([
        'name' => 'GPosts',
        'slug' => 'gposts',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'title',
        'type' => FieldTypeEnum::String,
    ]);

    $role = Role::query()->where('name', RoleEnum::Public->value)->firstOrFail();
    CollectionPermission::query()->updateOrCreate(
        [
            'role_id' => $role->id,
            'collection_id' => $collection->id,
            'action' => CollectionPermissionActionEnum::Read->value,
        ],
        ['allowed' => true, 'rules' => null],
    );
    app(CollectionPermissionGuardService::class)->forget($role->id);

    $item = $collection->items()->create([]);
    app(CollectionItemValuesWriterService::class)->sync(
        $item,
        $collection,
        app(CollectionItemDataNormalizerService::class)->normalize($collection, ['title' => 'Hi'], true),
    );

    $response = $this->postJson('/api/graphql', [
        'query' => 'query { items(collection: "gposts") { data { id data } meta { total } } }',
    ]);

    $response->assertOk();
    expect($response->json('errors'))->toBeNull()
        ->and($response->json('data.items.meta.total'))->toBe(1)
        ->and($response->json('data.items.data.0.data.title'))->toBe('Hi');
});

test('graphql pages the collection catalog and caps the legacy list', function (): void {
    $collections = Collection::factory()->count(101)->create();
    foreach ($collections as $collection) {
        grantPublicActions($collection, [CollectionPermissionActionEnum::Read]);
    }
    Collection::factory()->create();

    $first = $this->postJson('/api/graphql', ['query' => '{ collections { slug } collectionsConnection { data { slug } showing total nextCursor } }'])
        ->assertOk()->assertJsonMissingPath('errors')->assertJsonCount(100, 'data.collections')
        ->assertJsonPath('data.collectionsConnection.showing', 100)->assertJsonPath('data.collectionsConnection.total', 101);

    $this->postJson('/api/graphql', [
        'query' => 'query ($after: String!) { collectionsConnection(after: $after) { data { slug } showing nextCursor } }',
        'variables' => ['after' => $first->json('data.collectionsConnection.nextCursor')],
    ])->assertOk()->assertJsonMissingPath('errors')->assertJsonPath('data.collectionsConnection.showing', 1)
        ->assertJsonPath('data.collectionsConnection.data.0.slug', $collections->last()->slug)
        ->assertJsonPath('data.collectionsConnection.nextCursor', null);
});

test('graphql returns the authorization message when a collection grant is missing', function (string $query, string $field) {
    config(['app.debug' => false]);
    Collection::factory()->create(['slug' => 'restricted']);

    $this->postJson('/api/graphql', ['query' => $query])
        ->assertOk()
        ->assertJsonPath('errors.0.path', [$field])
        ->assertJsonPath('errors.0.message', 'This action is unauthorized for the collection.')
        ->assertJsonMissingPath('errors.0.extensions.trace');
})->with([
    'collection metadata' => ['{ collection(slug: "restricted") { slug } }', 'collection'],
    'collection items' => ['{ items(collection: "restricted") { meta { total } } }', 'items'],
    'collection mutation' => ['mutation { createItem(collection: "restricted", data: {}) { id } }', 'createItem'],
]);

/**
 * Public collection with title field and the given public-role grants.
 *
 * @param  list<CollectionPermissionActionEnum>  $actions
 */
function graphqlDatesCollection(array $actions): Collection
{
    $collection = Collection::query()->create([
        'name' => 'GDates',
        'slug' => 'gdates',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'title',
        'type' => FieldTypeEnum::String,
    ]);

    $role = Role::query()->where('name', RoleEnum::Public->value)->firstOrFail();

    foreach ($actions as $action) {
        CollectionPermission::query()->updateOrCreate(
            ['role_id' => $role->id, 'collection_id' => $collection->id, 'action' => $action->value],
            ['allowed' => true, 'rules' => null],
        );
    }

    app(CollectionPermissionGuardService::class)->forget($role->id);

    return $collection;
}

test('graphql item query serves created_at and updated_at as DateTime', function () {
    $collection = graphqlDatesCollection([CollectionPermissionActionEnum::Read]);
    $item = $collection->items()->create([]);
    app(CollectionItemValuesWriterService::class)->sync(
        $item,
        $collection,
        app(CollectionItemDataNormalizerService::class)->normalize($collection, ['title' => 'Dated'], true),
    );

    $response = $this->postJson('/api/graphql', [
        'query' => 'query ($id: ID!) { item(collection: "gdates", id: $id) { id created_at updated_at } }',
        'variables' => ['id' => (string) $item->id],
    ])->assertOk();

    expect($response->json('errors'))->toBeNull()
        ->and($response->json('data.item.created_at'))->toBe($item->fresh()->created_at->format('Y-m-d H:i:s'))
        ->and($response->json('data.item.updated_at'))->toBe($item->fresh()->updated_at->format('Y-m-d H:i:s'));
});

test('graphql hides unreadable items and reports write filter denials', function () {
    config(['app.debug' => false]);
    $collection = graphqlDatesCollection([CollectionPermissionActionEnum::Read, CollectionPermissionActionEnum::Delete]);
    $item = $collection->items()->create([]);
    $role = publicRole();

    $grant = CollectionPermission::query()
        ->whereBelongsTo($role)
        ->whereBelongsTo($collection)
        ->where('action', CollectionPermissionActionEnum::Read)
        ->firstOrFail();
    $grant->update(['rules' => [
        'fields' => [],
        'item_filter' => [
            'logic' => 'and',
            'rules' => [['field' => 'title', 'operator' => 'equals', 'value' => 'Published']],
        ],
    ]]);
    app(CollectionPermissionGuardService::class)->forget($role->id);

    $this->postJson('/api/graphql', [
        'query' => 'query ($id: ID!) { item(collection: "gdates", id: $id) { id } }',
        'variables' => ['id' => (string) $item->id],
    ])
        ->assertOk()
        ->assertJsonPath('data.item', null)
        ->assertJsonMissingPath('errors');

    $this->postJson('/api/graphql', [
        'query' => 'mutation ($id: ID!) { deleteItem(collection: "gdates", id: $id) }',
        'variables' => ['id' => (string) $item->id],
    ])
        ->assertOk()
        ->assertJsonPath('errors.0.path', ['deleteItem'])
        ->assertJsonPath('errors.0.message', 'Not Found');

    expect($item->fresh())->not->toBeNull();
});

test('graphql createItem and updateItem return DateTime timestamps', function () {
    graphqlDatesCollection([
        CollectionPermissionActionEnum::Read,
        CollectionPermissionActionEnum::Create,
        CollectionPermissionActionEnum::Update,
    ]);

    $created = $this->postJson('/api/graphql', [
        'query' => 'mutation { createItem(collection: "gdates", data: {title: "New"}) { id created_at updated_at } }',
    ])->assertOk();

    expect($created->json('errors'))->toBeNull()
        ->and($created->json('data.createItem.created_at'))->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/');

    $updated = $this->postJson('/api/graphql', [
        'query' => 'mutation ($id: ID!) { updateItem(collection: "gdates", id: $id, data: {title: "Edited"}) { id updated_at } }',
        'variables' => ['id' => $created->json('data.createItem.id')],
    ])->assertOk();

    expect($updated->json('errors'))->toBeNull()
        ->and($updated->json('data.updateItem.updated_at'))->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/');
});

test('graphql names a refused request instead of an internal server error', function (string $query, string $message) {
    config(['app.debug' => false]);
    graphqlDatesCollection([
        CollectionPermissionActionEnum::Read,
        CollectionPermissionActionEnum::Create,
        CollectionPermissionActionEnum::Update,
        CollectionPermissionActionEnum::Delete,
    ]);

    $this->postJson('/api/graphql', ['query' => $query])
        ->assertOk()
        ->assertJsonPath('errors.0.message', $message);
})->with([
    'unknown item, delete' => ['mutation { deleteItem(collection: "gdates", id: "999") }', 'Not Found'],
    'unknown item, update' => ['mutation { updateItem(collection: "gdates", id: "999", data: {title: "x"}) { id } }', 'Not Found'],
    'unknown collection' => ['{ items(collection: "nope") { meta { total } } }', 'Collection not found.'],
    'unknown field' => ['mutation { createItem(collection: "gdates", data: {nope: "x"}) { id } }', 'Unknown field nope.'],
]);
