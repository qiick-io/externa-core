<?php

declare(strict_types=1);

use App\Actions\Collections\MoveCollectionItemAction;
use App\Data\Api\ApiAccessData;
use App\Enums\FieldTypeEnum;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Services\Api\CollectionPermissionSyncService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

it('authorizes the saved and proposed values of filtered API key writes', function (): void {
    $collection = makePostsCollection();
    CollectionField::factory()->for($collection)->create(['name' => 'status', 'type' => FieldTypeEnum::String]);
    $credential = makeApiKeyForRole();
    $filter = ['logic' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'ready']]];
    app(CollectionPermissionSyncService::class)->sync($credential['role'], [$collection->id => [
        'read' => true, 'create' => true, 'update' => true, 'rules' => ['item_filter' => $filter],
    ]]);

    $path = '/api/v1/collections/posts/items';
    $this->withToken($credential['plain'])->postJson($path, ['data' => ['status' => 'draft']])->assertForbidden();
    expect($collection->items()->count())->toBe(0);

    $created = $this->postJson($path, ['data' => ['status' => 'ready']])->assertCreated();
    $itemId = $created->json('data.id');
    $this->patchJson($path.'/'.$itemId, ['data' => ['status' => 'draft']])->assertForbidden();
    $this->getJson($path.'/'.$itemId)->assertOk()->assertJsonPath('data.data.status', 'ready');

    $outside = CollectionItem::factory()->for($collection)->create();
    app(CollectionItemValuesWriterService::class)->sync($outside, $collection, ['status' => 'draft']);
    $this->patchJson($path.'/'.$outside->id, ['data' => ['status' => 'ready']])->assertForbidden();
    expect(app(CollectionItemValuesAssemblerService::class)->assemble($outside->refresh()))->toBe(['status' => 'draft']);
    $this->patchJson($path.'/'.$itemId, ['data' => ['status' => 'ready']])->assertOk();

    $this->artisan('externa:report-api-key-upgrade')
        ->expectsOutputToContain('"operation":"checkProposedValues","keyPublicId":"'.$credential['key']->uuid.'","collectionSlug":"posts","action":"create"')
        ->expectsOutputToContain('"operation":"checkProposedValues","keyPublicId":"'.$credential['key']->uuid.'","collectionSlug":"posts","action":"update"');
});

it('leaves both the published item and its draft intact when a filtered key moves outside the filter', function (): void {
    $collection = makePostsCollection();
    $collection->forceFill(['versioning' => true])->save();
    CollectionField::factory()->for($collection)->create([
        'name' => 'status',
        'type' => FieldTypeEnum::Select,
        'settings' => ['options' => [['label' => 'Ready', 'value' => 'ready'], ['label' => 'Draft', 'value' => 'draft']]],
    ]);
    $credential = makeApiKeyForRole();
    app(CollectionPermissionSyncService::class)->sync($credential['role'], [$collection->id => [
        'read' => true, 'update' => true,
        'rules' => ['item_filter' => ['logic' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'ready']]]],
    ]]);

    $item = CollectionItem::factory()->for($collection)->create(['draft_data' => ['status' => 'ready'], 'board_sort' => 1000]);
    app(CollectionItemValuesWriterService::class)->sync($item, $collection, ['status' => 'ready']);
    $request = new Request;
    $request->attributes->set('apiAccess', new ApiAccessData('api_key', $credential['role'], $credential['key']));

    expect(fn () => app(MoveCollectionItemAction::class)->execute(
        $request, $collection, $item, ['status' => 'draft'], MoveCollectionItemAction::SOURCE_BOARD,
    ))->toThrow(HttpException::class, 'This item is outside your permission filter.');

    $item->refresh();
    expect(app(CollectionItemValuesAssemblerService::class)->assemble($item))->toBe(['status' => 'ready'])
        ->and($item->draft_data)->toBe(['status' => 'ready'])
        ->and($item->board_sort)->toBe(1000);
});
