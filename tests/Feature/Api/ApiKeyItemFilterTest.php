<?php

declare(strict_types=1);

use App\Enums\ApiKeyScopeEnum;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionPermission;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionGuardService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/*
 * A key never reaches more than its own role allows, nor more than its owner may see: an item has
 * to pass the item filter of both.
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->posts = makePostsCollection();
    foreach (['region', 'status'] as $name) {
        CollectionField::factory()->create(['collection_id' => $this->posts->id, 'name' => $name, 'type' => FieldTypeEnum::String]);
    }
    $this->owner = User::factory()->create();
    // The alternatives of the owner's two roles must stay one condition next to the key's filter.
    foreach (['published', 'archived'] as $status) {
        $role = Role::factory()->create();
        filteredGrants($role, $this->posts, 'status', $status);
        $this->owner->assignRole($role);
    }
    $auth = makeApiKeyForRole();
    filteredGrants($auth['role'], $this->posts, 'region', 'eu');
    $auth['key']->forceFill(['owner_id' => $this->owner->id, 'scopes' => [ApiKeyScopeEnum::CollectionsRead->value, ApiKeyScopeEnum::CollectionsWrite->value]])->save();
    $this->token = $auth['plain'];
    $this->items = collect([
        'both' => ['eu', 'published'], 'both, second role' => ['eu', 'archived'], 'key only' => ['eu', 'draft'], 'owner only' => ['us', 'published'],
        'owner only, second role' => ['us', 'archived'], 'neither' => ['us', 'draft'],
    ])->map(function (array $values): CollectionItem {
        $item = $this->posts->items()->create([]);
        foreach (array_combine(['region', 'status'], $values) as $name => $value) {
            $item->fieldValues()->create(['field_id' => $this->posts->fields()->where('name', $name)->sole()->id, 'value' => $value]);
        }

        return $item;
    });
});

function filteredGrants(Role $role, Collection $collection, string $field, string $value): void
{
    grantRoleActions($role, $collection, CollectionPermissionActionEnum::cases());
    CollectionPermission::query()->where('role_id', $role->id)->get()->each->update(['rules' => [
        'item_filter' => ['logic' => 'and', 'rules' => [['field' => $field, 'operator' => 'equals', 'value' => $value]]],
    ]]);
    app(CollectionPermissionGuardService::class)->forget($role->id);
}

it('lists only items inside the filter of the key and of its owner', function (): void {
    $allowed = [$this->items['both']->id, $this->items['both, second role']->id];

    expect($this->withToken($this->token)->getJson('/api/v1/collections/posts/items')->assertOk()->json('data.*.id'))->toEqualCanonicalizing($allowed);
    $graphql = $this->postJson('/api/graphql', ['query' => '{ items(collection: "posts") { data { id } } }'])->assertOk()->assertJsonMissingPath('errors');
    expect(array_map(intval(...), $graphql->json('data.items.data.*.id')))->toEqualCanonicalizing($allowed);
});

it('reads, changes and deletes only such items', function (string $name, bool $isAllowed): void {
    $url = '/api/v1/collections/posts/items/'.$this->items[$name]->id;
    $this->withToken($this->token);

    $this->getJson($url)->assertStatus($isAllowed ? 200 : 404);
    $this->patchJson($url, ['data' => ['region' => 'eu']])->assertStatus($isAllowed ? 200 : 403);
    $this->deleteJson($url)->assertStatus($isAllowed ? 204 : 403);
    expect($this->items[$name]->fresh()->trashed())->toBe($isAllowed);
})->with([
    ['both', true], ['both, second role', true], ['key only', false], ['owner only', false], ['owner only, second role', false], ['neither', false],
]);
