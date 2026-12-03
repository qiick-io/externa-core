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
use App\Services\Api\PublicApiResponseCacheService;
use App\Services\Collections\CollectionItemDataNormalizerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->withoutVite();
});

/**
 * Put the readable item first so later items compete for the first page or search slot.
 *
 * @return array{Collection, CollectionItem, CollectionItem}
 */
function createItemsForRepeatedRoleConditions(Role $role): array
{
    $collection = Collection::factory()->create(['slug' => 'library']);
    CollectionField::factory()->for($collection)->create([
        'name' => 'status',
        'type' => FieldTypeEnum::String,
        'translatable' => false,
    ]);

    CollectionPermission::query()->create([
        'role_id' => $role->id,
        'collection_id' => $collection->id,
        'action' => CollectionPermissionActionEnum::Read->value,
        'allowed' => true,
        'rules' => [
            'item_filter' => [
                'logic' => 'and',
                'rules' => [
                    ['field' => 'status', 'operator' => 'not_equals', 'value' => 'archived book'],
                    ['field' => 'status', 'operator' => 'not_equals', 'value' => 'reserved book'],
                ],
            ],
        ],
    ]);

    $normalizer = app(CollectionItemDataNormalizerService::class);
    $writer = app(CollectionItemValuesWriterService::class);
    $items = [];

    foreach (['available book', 'archived book', 'reserved book'] as $status) {
        $item = CollectionItem::factory()->for($collection)->create();
        $writer->sync($item, $collection, $normalizer->normalize($collection, ['status' => $status], true));
        $items[] = $item;
    }

    return [$collection, $items[0], $items[1]];
}

test('REST list totals and item detail agree on repeated role conditions', function (): void {
    [, $readableItem, $archivedItem] = createItemsForRepeatedRoleConditions(publicRole());

    $this->getJson('/api/v1/collections/library/items/'.$readableItem->id)
        ->assertOk();
    $this->getJson('/api/v1/collections/library/items/'.$archivedItem->id)
        ->assertNotFound();

    $this->getJson('/api/v1/collections/library/items?per_page=1')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $readableItem->id);
});

test('GraphQL list applies all repeated role conditions before paginating', function (): void {
    [, $readableItem] = createItemsForRepeatedRoleConditions(publicRole());

    $this->postJson('/api/graphql', [
        'query' => 'query { items(collection: "library", perPage: 1) { data { id } meta { total } } }',
    ])->assertOk()
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.items.meta.total', 1)
        ->assertJsonPath('data.items.data.0.id', (string) $readableItem->id);
});

test('public item lists discard cached results from earlier rule evaluation', function (): void {
    $cache = app(PublicApiResponseCacheService::class);
    $version = $cache->version(1);
    Cache::put("public.api.v1.items.library.v{$version}.list", ['cached'], 120);

    $result = $cache->remember($cache->itemsKey('library', $version, 'list'), fn (): array => ['fresh']);

    expect($result)->toBe(['fresh']);
});

test('admin item list applies repeated conditions within each role grant', function (): void {
    $user = grantCollectionPermissions(User::factory()->create());
    [$collection, $readableItem] = createItemsForRepeatedRoleConditions($user->roles()->firstOrFail());

    $anotherRole = Role::factory()->create();
    $user->assignRole($anotherRole);
    CollectionPermission::query()->create([
        'role_id' => $anotherRole->id,
        'collection_id' => $collection->id,
        'action' => CollectionPermissionActionEnum::Read->value,
        'allowed' => true,
        'rules' => [
            'item_filter' => [
                'logic' => 'and',
                'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'reserved book']],
            ],
        ],
    ]);
    $reservedItem = $collection->items()->latest('id')->firstOrFail();

    $this->actingAs($user)->get(route('collections.items.index', $collection))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('items.total', 2)
            ->where('items.data.0.id', $reservedItem->id)
            ->where('items.data.1.id', $readableItem->id)
            ->etc());
});

test('item search applies repeated role conditions before the result limit', function (): void {
    $user = grantCollectionPermissions(User::factory()->create(), [
        PermissionEnum::CanShowCollections->value,
        PermissionEnum::CanUseAi->value,
    ]);
    [$collection, $readableItem] = createItemsForRepeatedRoleConditions($user->roles()->firstOrFail());

    $this->actingAs($user)->getJson(route('ai.context.items', [
        'collection_id' => $collection->id,
        'search' => 'book',
        'limit' => 1,
    ]))->assertOk()
        ->assertJsonCount(1, 'items')
        ->assertJsonPath('items.0.id', $readableItem->id);
});

test('item export includes only rows meeting all repeated role conditions', function (): void {
    $user = grantCollectionPermissions(User::factory()->create());
    [$collection, $readableItem] = createItemsForRepeatedRoleConditions($user->roles()->firstOrFail());

    $response = $this->actingAs($user)->get(route('collections.items.export', [
        'collection' => $collection,
        'format' => 'json',
    ]))->assertOk()
        ->assertHeader('X-Export-Total-Matched', '1');

    expect(json_decode($response->streamedContent(), true))->toBe([
        ['id' => $readableItem->id, 'status' => 'available book'],
    ]);
});
