<?php

use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

/**
 * @return array{user: User, collection: Collection, item: CollectionItem}
 */
function staleUpdateKitchen(): array
{
    $user = grantCollectionPermissions(User::factory()->create());
    $collection = Collection::factory()->create();
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'title',
        'type' => FieldTypeEnum::String,
    ]);
    $item = $collection->items()->create([]);

    return compact('user', 'collection', 'item');
}

test('item update rejects stale expected_updated_at', function () {
    ['user' => $user, 'collection' => $collection, 'item' => $item] = staleUpdateKitchen();
    $this->actingAs($user);

    $item->touch();
    $stale = $item->updated_at?->copy()->subMinute()?->toIso8601String();

    $this->put(route('collections.items.update', [$collection, $item]), [
        'expected_updated_at' => $stale,
        'data' => ['title' => 'fresh'],
    ])->assertSessionHasErrors('expected_updated_at');
});

test('item update accepts matching expected_updated_at', function () {
    ['user' => $user, 'collection' => $collection, 'item' => $item] = staleUpdateKitchen();
    $this->actingAs($user);

    $expected = $item->fresh()->updated_at?->toIso8601String();

    $this->put(route('collections.items.update', [$collection, $item]), [
        'expected_updated_at' => $expected,
        'data' => ['title' => 'fresh'],
    ])->assertRedirect();
});

test('singleton content rejects a save that started before another one', function () {
    ['user' => $user, 'collection' => $collection] = staleUpdateKitchen();
    $collection->update(['is_singleton' => true]);
    $this->actingAs($user);
    $url = route('collections.singleton-content', $collection);
    $loaded = $this->get(route('collections.show', $collection))->inertiaProps('singletonUpdatedAt');

    $this->travel(1)->minutes();
    $this->put($url, ['expected_updated_at' => $loaded, 'data' => ['title' => 'first tab']])->assertSessionHasNoErrors();
    $this->put($url, ['expected_updated_at' => $loaded, 'data' => ['title' => 'second tab']])->assertSessionHasErrors('expected_updated_at');

    expect($collection->items()->sole()->fieldValues()->value('value'))->toBe('first tab');
});
