<?php

use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Services\Collections\CollectionItemDataNormalizerService;
use App\Services\Collections\CollectionItemValuesAssemblerService;
use App\Services\Collections\CollectionItemValuesWriterService;
use App\Services\Settings\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    app(SettingsRepositoryService::class)->setMany(SettingsRepositoryService::SCOPE_PROJECT, 'project', [
        'content_locales' => ['en', 'it'],
        'default_content_locale' => 'en',
        'fallback_content_locales' => ['en', 'it'],
    ]);

    $this->collection = Collection::query()->create([
        'name' => 'Partial',
        'slug' => 'partial',
        'is_singleton' => false,
        'sort_order' => 1,
    ]);
    foreach (['title' => true, 'body' => false] as $name => $translatable) {
        CollectionField::factory()->create([
            'collection_id' => $this->collection->id,
            'name' => $name,
            'type' => FieldTypeEnum::String,
            'translatable' => $translatable,
        ]);
    }
    grantPublicActions($this->collection, [
        CollectionPermissionActionEnum::Read,
        CollectionPermissionActionEnum::Update,
    ]);

    $this->item = $this->collection->items()->create([]);
    $normalized = app(CollectionItemDataNormalizerService::class)->normalize($this->collection, [
        'title' => ['en' => 'Hello', 'it' => 'Ciao'],
        'body' => 'Keep me',
    ], true);
    app(CollectionItemValuesWriterService::class)->sync($this->item, $this->collection, $normalized);
});

function partialItemValues(CollectionItem $item): array
{
    return app(CollectionItemValuesAssemblerService::class)->assemble($item->fresh());
}

it('keeps omitted fields and locales on public API PATCH', function (): void {
    $this->patchJson("/api/v1/collections/partial/items/{$this->item->id}", [
        'data' => ['title' => ['it' => 'Salve']],
    ])->assertOk();

    expect(partialItemValues($this->item))->toMatchArray([
        'title' => ['en' => 'Hello', 'it' => 'Salve'],
        'body' => 'Keep me',
    ]);
});

it('keeps omitted fields on GraphQL updateItem', function (): void {
    $this->postJson('/api/graphql', [
        'query' => 'mutation ($c: String!, $id: ID!, $d: JSON!) { updateItem(collection: $c, id: $id, data: $d) { id } }',
        'variables' => ['c' => 'partial', 'id' => (string) $this->item->id, 'd' => ['body' => 'Changed']],
    ])->assertOk()->assertJsonMissingPath('errors');

    expect(partialItemValues($this->item))->toMatchArray([
        'title' => ['en' => 'Hello', 'it' => 'Ciao'],
        'body' => 'Changed',
    ]);
});

it('rolls back the value sync when an insert fails', function (): void {
    // Bulk insert bypasses Eloquent creating hooks — fail at the query layer instead.
    DB::listen(function ($query): void {
        if (str_starts_with(strtolower($query->sql), 'insert into')
            && str_contains(strtolower($query->sql), 'collections_items_values')) {
            throw new RuntimeException('insert failed');
        }
    });

    $normalized = app(CollectionItemDataNormalizerService::class)->normalize($this->collection, [
        'title' => ['en' => 'New'],
        'body' => 'boom',
    ]);

    expect(fn () => app(CollectionItemValuesWriterService::class)->sync($this->item, $this->collection, $normalized))
        ->toThrow(RuntimeException::class);

    expect(partialItemValues($this->item))->toMatchArray([
        'title' => ['en' => 'Hello', 'it' => 'Ciao'],
        'body' => 'Keep me',
    ]);
});

it('does not ask for a required field the item already has', function (): void {
    CollectionField::query()->where('name', 'title')->update(['settings' => ['required' => true]]);
    $url = "/api/v1/collections/partial/items/{$this->item->id}";

    $this->patchJson($url, ['data' => ['body' => 'New']])->assertOk();
    $this->patchJson($url, ['data' => ['title' => ['it' => '']]])->assertOk();
    $this->patchJson('/api/v1/collections/partial/items/batch', ['items' => [['id' => $this->item->id, 'data' => ['body' => 'Batch']]]])->assertOk();
    $this->postJson('/api/graphql', [
        'query' => 'mutation ($id: ID!, $data: JSON!) { updateItem(collection: "partial", id: $id, data: $data) { id } }',
        'variables' => ['id' => $this->item->id, 'data' => ['body' => 'GraphQL']],
    ])->assertOk()->assertJsonMissingPath('errors');

    expect(partialItemValues($this->item))->toMatchArray(['title' => ['en' => 'Hello'], 'body' => 'GraphQL']);
});

it('still refuses an update that leaves a required field empty', function (): void {
    $url = "/api/v1/collections/partial/items/{$this->item->id}";
    $this->patchJson($url, ['data' => ['body' => null]])->assertOk();
    CollectionField::query()->where('name', 'body')->update(['settings' => ['required' => true]]);

    $this->patchJson($url, ['data' => ['body' => '']])->assertJsonValidationErrors('data.body');
    $this->patchJson($url, ['data' => ['title' => ['it' => 'Salve']]])->assertJsonValidationErrors('data.body');
});

it('reads the stored values for a conditional required field', function (): void {
    CollectionField::factory()->create([
        'collection_id' => $this->collection->id, 'name' => 'note', 'type' => FieldTypeEnum::String,
        'settings' => ['conditions' => ['logic' => 'and', 'required' => true, 'rules' => [['field' => 'body', 'operator' => 'equals', 'value' => 'Keep me']]]],
    ]);
    $url = "/api/v1/collections/partial/items/{$this->item->id}";

    $this->patchJson($url, ['data' => ['note' => '']])->assertJsonValidationErrors('data.note');
    $this->patchJson($url, ['data' => ['note' => 'Because']])->assertOk();
});
