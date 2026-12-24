<?php

declare(strict_types=1);

use App\Ai\Tools\ManageCollectionItems;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionSyncService;
use App\Services\Collections\CollectionItemValuesWriterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Laravel\Ai\Tools\Request as ToolRequest;

/*
 * A record the caller may not see answers exactly like a record that does not exist
 * (GHSA-pvc6-rx6c-2qr3).
 */

const MISSING_ITEM_ID = 987654;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->posts = Collection::query()->create(['name' => 'Posts', 'slug' => 'posts', 'is_singleton' => false, 'sort_order' => 1]);
    CollectionField::factory()->create(['collection_id' => $this->posts->id, 'name' => 'status', 'type' => FieldTypeEnum::String]);
    $this->draft = $this->posts->items()->create([]);
    app(CollectionItemValuesWriterService::class)->sync($this->draft, $this->posts, ['status' => 'draft']);
    $this->publishedOnly = [$this->posts->id => [
        'read' => true, 'update' => true, 'delete' => true,
        'rules' => ['item_filter' => ['logic' => 'and', 'rules' => [['field' => 'status', 'operator' => 'equals', 'value' => 'published']]]],
    ]];
});

function publishedOnlyEditor(array $grants): User
{
    $role = Role::factory()->create(['name' => 'published-only']);
    $role->givePermissionTo(array_map(fn (PermissionEnum $permission): string => $permission->value, [
        PermissionEnum::CanShowCollections, PermissionEnum::CanCreateCollections, PermissionEnum::CanEditCollections,
        PermissionEnum::CanDeleteCollections, PermissionEnum::CanRestoreCollections,
    ]));
    app(CollectionPermissionSyncService::class)->sync($role, $grants);

    return User::factory()->create()->assignRole($role);
}

it('answers a hidden item like a missing one in the public API', function (string $method): void {
    app(CollectionPermissionSyncService::class)->sync(Role::findByName('public'), $this->publishedOnly);
    $answer = fn (int $id): array => (function ($response): array {
        return [$response->status(), $response->json('message')];
    })($this->json($method, "/api/v1/collections/posts/items/{$id}", ['data' => ['status' => 'published']]));

    expect($answer($this->draft->id))->toBe($answer(MISSING_ITEM_ID))->and($answer($this->draft->id)[0])->toBe(404);
})->with(['GET', 'PATCH', 'DELETE']);

it('answers a hidden item like a missing one in batches and GraphQL', function (): void {
    app(CollectionPermissionSyncService::class)->sync(Role::findByName('public'), $this->publishedOnly);
    $ids = [$this->draft->id, MISSING_ITEM_ID];

    $updated = $this->patchJson('/api/v1/collections/posts/items/batch', ['items' => array_map(fn (int $id): array => ['id' => $id, 'data' => ['status' => 'published']], $ids)])->json('data');
    $deleted = $this->deleteJson('/api/v1/collections/posts/items/batch', ['ids' => $ids])->json('data');
    $graphql = fn (int $id): mixed => $this->postJson('/api/graphql', [
        'query' => 'mutation ($id: ID!, $data: JSON!) { updateItem(collection: "posts", id: $id, data: $data) { id } }',
        'variables' => ['id' => $id, 'data' => ['status' => 'published']],
    ])->json('errors.0.message');

    expect($updated[0]['error'])->toBe($updated[1]['error'])->and($updated[0]['error']['status'])->toBe(404)
        ->and($deleted[0]['error'])->toBe($deleted[1]['error'])
        ->and($graphql($this->draft->id))->not->toBeNull()->toBe($graphql(MISSING_ITEM_ID))
        ->and($this->draft->fresh())->not->toBeNull();
});

it('answers a hidden item like a missing one in the app and the assistant', function (): void {
    config()->set('ai.tools.destructive_enabled', true);
    $this->actingAs(publishedOnlyEditor($this->publishedOnly));

    $this->putJson(route('collections.items.update', [$this->posts, $this->draft]), ['data' => ['status' => 'published']])->assertNotFound();
    $this->deleteJson(route('collections.items.destroy', [$this->posts, $this->draft]))->assertNotFound();
    $bulk = fn (int $id): mixed => $this->postJson(route('collections.items.bulk', $this->posts), ['action' => 'delete', 'ids' => [$id]])->assertUnprocessable()->json();
    $tool = fn (int $id): string => (string) (new ManageCollectionItems)->handle(new ToolRequest([
        'action' => 'update', 'item_id' => $id, 'data_json' => '{"status":"published"}',
    ]));

    expect($bulk($this->draft->id))->toBe($bulk(MISSING_ITEM_ID))
        ->and([$tool($this->draft->id), $tool(MISSING_ITEM_ID)])->toBe(['Error: Item not found.', 'Error: Item not found.'])
        ->and($this->draft->fresh())->not->toBeNull();
});

it('does not tell the field names and items of a collection the person cannot reach', function (): void {
    $hidden = Collection::query()->create(['name' => 'Hidden', 'slug' => 'hidden', 'is_singleton' => false, 'sort_order' => 2]);
    CollectionField::factory()->create(['collection_id' => $hidden->id, 'name' => 'salary', 'type' => FieldTypeEnum::String, 'settings' => ['required' => true]]);
    $item = $hidden->items()->create([]);
    $this->actingAs(publishedOnlyEditor($this->publishedOnly));

    foreach ([['salary' => 'x'], ['nope' => 'x'], []] as $data) {
        $this->postJson(route('collections.items.store', $hidden), ['data' => $data])->assertForbidden();
        $this->putJson(route('collections.items.update', [$hidden, $item]), ['data' => $data])->assertForbidden();
    }

    foreach ([$item->id, MISSING_ITEM_ID] as $id) {
        $this->postJson(route('collections.items.bulk', $hidden), ['action' => 'delete', 'ids' => [$id]])->assertForbidden();
    }
});
