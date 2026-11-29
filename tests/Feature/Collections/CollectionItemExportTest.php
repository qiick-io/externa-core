<?php

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionPermission;
use App\Models\User;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Collections\CollectionItemDataNormalizerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use Database\Seeders\PermissionSeeder;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->withoutVite();
});

test('items export downloads filtered csv and json', function () {
    $user = grantCollectionPermissions(User::factory()->create());
    $this->actingAs($user);

    $collection = Collection::query()->create([
        'name' => 'Exportables',
        'slug' => 'exportables',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'title',
        'type' => FieldTypeEnum::String,
    ]);
    CollectionField::factory()->create([
        'collection_id' => $collection->id,
        'name' => 'status',
        'type' => FieldTypeEnum::String,
    ]);

    $writer = app(CollectionItemValuesWriterService::class);
    $normalizer = app(CollectionItemDataNormalizerService::class);

    $published = $collection->items()->create([]);
    $writer->sync($published, $collection, $normalizer->normalize($collection, [
        'title' => 'Public',
        'status' => 'published',
    ], true));

    $draft = $collection->items()->create([]);
    $writer->sync($draft, $collection, $normalizer->normalize($collection, [
        'title' => 'Secret',
        'status' => 'draft',
    ], true));

    $csv = $this->get(route('collections.items.export', [
        'collection' => $collection->id,
        'format' => 'csv',
        'filter' => ['status' => ['_eq' => 'published']],
    ]));
    $csv->assertOk();
    expect($csv->headers->get('content-disposition'))->toContain('exportables-items.csv');
    $body = $csv->streamedContent();
    expect($body)->toContain('Public')
        ->and($body)->not->toContain('Secret')
        ->and($csv->headers->get('X-Export-Rows'))->toBe('1');

    $json = $this->get(route('collections.items.export', [
        'collection' => $collection->id,
        'format' => 'json',
        'filter' => ['status' => ['_eq' => 'published']],
    ]));
    $json->assertOk();
    $decoded = json_decode($json->streamedContent(), true);
    expect($decoded)->toHaveCount(1)
        ->and($decoded[0]['title'] ?? null)->toBe('Public');
});

test('items export never filters on a field the user cannot read', function () {
    $user = grantCollectionPermissions(User::factory()->create());
    $this->actingAs($user);

    $collection = Collection::query()->create([
        'name' => 'Restricted exports',
        'slug' => 'restricted-exports',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    foreach (['title', 'status'] as $fieldName) {
        CollectionField::factory()->create([
            'collection_id' => $collection->id,
            'name' => $fieldName,
            'type' => FieldTypeEnum::String,
        ]);
    }

    $item = $collection->items()->create([]);
    app(CollectionItemValuesWriterService::class)->sync($item, $collection, app(CollectionItemDataNormalizerService::class)->normalize($collection, [
        'title' => 'Public',
        'status' => 'published',
    ], true));

    $roleId = $user->roles()->firstOrFail()->id;
    CollectionPermission::query()->create([
        'role_id' => $roleId,
        'collection_id' => $collection->id,
        'action' => CollectionPermissionActionEnum::Read->value,
        'allowed' => true,
        'rules' => [
            'fields' => [
                'title' => ['read' => true, 'create' => false, 'update' => false],
                'status' => ['read' => false, 'create' => false, 'update' => false],
            ],
            'item_filter' => null,
        ],
    ]);
    app(CollectionPermissionGuardService::class)->forget($roleId);

    $export = fn (array $filter) => $this->get(route('collections.items.export', [
        'collection' => $collection->id,
        'format' => 'json',
        'filter' => $filter,
    ]))->assertOk();

    expect($export(['status' => ['_eq' => 'published']])->headers->get('X-Export-Total-Matched'))->toBe('0')
        ->and($export(['title' => ['_eq' => 'Public']])->headers->get('X-Export-Total-Matched'))->toBe('1');
});
