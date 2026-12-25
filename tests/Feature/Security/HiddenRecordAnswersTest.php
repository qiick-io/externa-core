<?php

declare(strict_types=1);

use App\Ai\Tools\ManageCollectionItems;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Models\ApiKey;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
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

/** @return array{0: Collection, 1: CollectionItem} */
function hiddenCollectionWithItem(): array
{
    $hidden = Collection::query()->create(['name' => 'Hidden', 'slug' => 'hidden', 'is_singleton' => false, 'sort_order' => 2, 'versioning' => true]);
    CollectionField::factory()->create(['collection_id' => $hidden->id, 'name' => 'salary', 'type' => FieldTypeEnum::String]);

    return [$hidden, $hidden->items()->create([])];
}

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

it('gives the assistant the same answer for items it cannot reach and missing items', function (): void {
    config()->set('ai.tools.destructive_enabled', true);
    [$hidden, $item] = hiddenCollectionWithItem();
    $trashed = $hidden->items()->create([]);
    $trashed->delete();
    $user = publishedOnlyEditor($this->publishedOnly);
    $user->givePermissionTo(PermissionEnum::CanForceDeleteCollections->value);
    $this->actingAs($user);
    $tool = fn (array $arguments): string => (string) (new ManageCollectionItems)->handle(new ToolRequest($arguments));

    foreach (['get' => $item, 'update' => $item, 'publish' => $item, 'delete' => $item, 'restore' => $trashed, 'force_delete' => $item] as $action => $existing) {
        $arguments = ['action' => $action, ...($action === 'update' ? ['data_json' => '{"salary":"1"}'] : [])];

        expect($tool([...$arguments, 'item_id' => $existing->id]))->toContain('not found.')->toBe($tool([...$arguments, 'item_id' => MISSING_ITEM_ID]));
    }

    expect($item->fresh()->trashed())->toBeFalse()->and($trashed->fresh()->trashed())->toBeTrue();
});

it('tells the assistant neither the fields nor the existence of a collection it cannot reach', function (): void {
    config()->set('ai.tools.destructive_enabled', true);
    [$hidden] = hiddenCollectionWithItem();
    $this->actingAs(publishedOnlyEditor($this->publishedOnly));

    foreach (['create' => ['data_json' => '{"salary":"1"}'], 'bulk_delete' => [], 'bulk_update' => ['data_json' => '{"salary":"1"}'], 'list' => []] as $action => $extra) {
        foreach ([[$hidden->id, 'salary'], [$hidden->id, 'nope'], [MISSING_ITEM_ID, 'salary']] as [$collectionId, $field]) {
            $filter = in_array($action, ['list', 'create'], true) ? [] : ['filter_field' => $field, 'filter_value' => 'x'];

            expect((string) (new ManageCollectionItems)->handle(new ToolRequest(['action' => $action, 'collection_id' => $collectionId, ...$filter, ...$extra])))
                ->toBe('Error: Collection not found.');
        }
    }
});

it('keeps the bulk actions of a person with only the global permission', function (PermissionEnum $permission, string $action): void {
    config()->set('ai.tools.destructive_enabled', true);
    $this->actingAs(grantAiPermissions(User::factory()->create(), [$permission->value]));

    expect((string) (new ManageCollectionItems)->handle(new ToolRequest([
        'action' => $action, 'collection_id' => $this->posts->id, 'filter_field' => 'status', 'filter_value' => 'draft', 'data_json' => '{"status":"new"}',
    ])))->toMatch('/"(deleted|updated)": 1/');
})->with([[PermissionEnum::CanDeleteCollections, 'bulk_delete'], [PermissionEnum::CanEditCollections, 'bulk_update']]);

it('gives MCP clients the same answer for items they cannot reach and missing items', function (string $tool, array $arguments): void {
    config()->set('ai.mcp.enabled', true);
    [, $item] = hiddenCollectionWithItem();
    $user = publishedOnlyEditor($this->publishedOnly);
    $user->roles->sole()->givePermissionTo(PermissionEnum::CanUseAi->value);
    $secret = ApiKey::generateSecret();
    ApiKey::query()->create([
        'name' => 'MCP', 'key_prefix' => $secret['prefix'], 'key_hash' => $secret['hash'], 'role_id' => $user->roles->sole()->id,
        'owner_id' => $user->id, 'created_by' => $user->id, 'scopes' => [ApiKeyScopeEnum::McpWrite->value, ApiKeyScopeEnum::CollectionsWrite->value],
    ]);
    $answer = fn (int $id): mixed => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => ['item_id' => $id, ...$arguments], '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new stdClass,
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test', 'version' => '1'],
        ]],
    ], [
        'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call',
        'Mcp-Name' => $tool, 'Authorization' => 'Bearer '.$secret['plain'],
    ])->json('result.content.0.text');

    expect($answer($item->id))->toContain('Item not found.')->toBe($answer(MISSING_ITEM_ID));
})->with([['get_item', []], ['update_item', ['data_json' => '{"salary":"1"}']], ['publish_item', []]]);
