<?php

declare(strict_types=1);

use App\Ai\Tools\ExportCollection;
use App\Ai\Tools\ManageCollectionItems;
use App\Ai\Tools\ManageCollections;
use App\Ai\Tools\QueryCollectionItems;
use App\Enums\CollectionPermissionActionEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Models\Collection;
use App\Models\CollectionField;
use App\Models\CollectionItem;
use App\Models\CollectionPermission;
use App\Models\Role;
use App\Models\User;
use App\Services\Api\CollectionPermissionGuardService;
use App\Services\Chat\ChatService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Tools\Request as ToolRequest;

/*
 * A field rule without `read` keeps the value from the person, not only from the form: no page,
 * log or tool answer may contain it.
 */

const HIDDEN_VALUE = 'CLASSIFIED-9';

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->role = Role::factory()->create();
    $this->role->givePermissionTo([
        PermissionEnum::CanShowCollections->value, PermissionEnum::CanEditCollections->value, PermissionEnum::CanCreateCollections->value,
        PermissionEnum::CanShowActivityLogs->value, PermissionEnum::CanShowChat->value,
    ]);
    $this->user = User::factory()->create();
    $this->user->assignRole($this->role);
});

/** A collection whose `title` the role may not read, with one item that has a draft and a revision. */
function hiddenTitleItem(Role $role, bool $isSingleton = false): CollectionItem
{
    $collection = Collection::query()->create(['name' => 'Cases', 'slug' => 'cases-'.uniqid(), 'is_singleton' => $isSingleton, 'versioning' => true, 'sort_order' => 1]);
    foreach (['title', 'summary'] as $name) {
        CollectionField::factory()->create(['collection_id' => $collection->id, 'name' => $name, 'type' => FieldTypeEnum::String]);
    }

    return hiddenTitleRules($role, $collection, ['title' => HIDDEN_VALUE, 'summary' => 'Public summary']);
}

/** @param array<string, string> $values */
function hiddenTitleRules(Role $role, Collection $collection, array $values): CollectionItem
{
    grantRoleActions($role, $collection, CollectionPermissionActionEnum::cases());
    CollectionPermission::query()->where('collection_id', $collection->id)->get()
        ->each->update(['rules' => ['fields' => ['summary' => ['read' => true, 'create' => true, 'update' => true]]]]);
    app(CollectionPermissionGuardService::class)->forget($role->id);

    $item = $collection->items()->create([]);
    foreach ($values as $name => $value) {
        $item->fieldValues()->create(['field_id' => $collection->fields()->where('name', $name)->sole()->id, 'value' => $value]);
    }
    $item->update(['draft_data' => $values]);
    $item->revisions()->create(['data' => $values, 'meta' => ['source' => 'draft']]);

    return $item->fresh();
}

function expectWithoutHiddenValue(TestResponse $response): void
{
    expect($response->assertOk()->getContent())->toContain('Public summary')->not->toContain(HIDDEN_VALUE);
}

it('keeps a hidden field value out of every item page', function (): void {
    $item = hiddenTitleItem($this->role);
    $base = "/collections/{$item->collection_id}/items";
    $this->actingAs($this->user);

    foreach (["{$base}/{$item->id}", "{$base}/{$item->id}?version=published", $base, "{$base}/{$item->id}/revisions?json=1"] as $url) {
        expectWithoutHiddenValue($this->get($url));
    }
});

it('keeps it out of the singleton page', function (): void {
    $item = hiddenTitleItem($this->role, isSingleton: true);

    expectWithoutHiddenValue($this->actingAs($this->user)->get("/collections/{$item->collection_id}"));
});

it('cuts item drafts in the activity log to the readable fields', function (): void {
    $item = hiddenTitleItem($this->role);
    $unreadable = hiddenTitleItem(Role::factory()->create());

    expectWithoutHiddenValue($this->actingAs($this->user)->get('/activity-logs?per_page=100'));

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
    $unreadable->delete();
    expect($this->actingAs($superAdmin)->get('/activity-logs?per_page=100')->assertOk()->getContent())->toContain(HIDDEN_VALUE)
        ->and($item->exists)->toBeTrue();
});

it('does not name a chat after a hidden title', function (): void {
    $item = hiddenTitleItem($this->role);
    $chats = app(ChatService::class);

    expect($chats->itemLabel($item, $this->user))->toBe('#'.$item->id);

    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(RoleEnum::SuperAdmin->value);
    expect($chats->itemLabel($item, $superAdmin))->toBe(HIDDEN_VALUE);
});

it('does not sort by a hidden field', function (): void {
    $first = hiddenTitleItem($this->role);
    $second = hiddenTitleRules($this->role, $first->collection, ['title' => 'ZZZ', 'summary' => 'Public summary']);
    $order = fn (string $sort): array => array_column($this->actingAs($this->user)
        ->get("/collections/{$first->collection_id}/items?sort={$sort}&direction=asc")->assertOk()->inertiaProps('items.data')
        ?? $this->get("/collections/{$first->collection_id}/items?sort={$sort}&direction=asc")->inertiaProps('items'), 'id');

    expect($order('title'))->toBe($order('not-a-field'))->toBe([$second->id, $first->id]);
});

it('previews another role without revealing fields hidden from the viewer', function (): void {
    $this->user->assignRole(RoleEnum::Admin->value);
    $item = hiddenTitleItem($this->role);
    $other = Role::factory()->create();
    grantRoleActions($other, $item->collection, [CollectionPermissionActionEnum::Read]);

    expectWithoutHiddenValue($this->actingAs($this->user)->get("/collections/{$item->collection_id}/items/{$item->id}/preview-as-role?role_id={$other->id}"));
});

it('keeps it out of exports, the public API, GraphQL and the assistant tools', function (): void {
    $item = hiddenTitleItem($this->role);
    $collection = $item->collection;

    expect($this->actingAs($this->user)->get("/collections/{$collection->id}/items/export?format=json")->assertOk()->streamedContent())
        ->toContain('Public summary')->not->toContain(HIDDEN_VALUE);

    foreach ([
        (string) (new ExportCollection)->handle(new ToolRequest(['collection_id' => $collection->id, 'format' => 'csv'])),
        (string) (new QueryCollectionItems)->handle(new ToolRequest(['collection_id' => $collection->id])),
        (string) (new ManageCollectionItems)->handle(new ToolRequest(['action' => 'get', 'item_id' => $item->id])),
    ] as $result) {
        expect($result)->toContain('Public summary')->not->toContain(HIDDEN_VALUE);
    }

    auth()->logout();
    $headers = ['Authorization' => 'Bearer '.makeApiKeyForRole($this->role)['plain']];
    foreach (["/api/v1/collections/{$collection->slug}/items", "/api/v1/collections/{$collection->slug}/items/{$item->id}"] as $url) {
        expectWithoutHiddenValue($this->getJson($url, $headers));
    }
    expectWithoutHiddenValue($this->postJson('/api/graphql', ['query' => "{ item(collection: \"{$collection->slug}\", id: {$item->id}) { data } }"], $headers));
});

it('refuses to convert a field whose values are partly hidden', function (): void {
    $item = hiddenTitleItem($this->role);
    $fields = $item->collection->fields()->pluck('id', 'name');
    $this->actingAs($this->user);
    $convert = fn (string $name): TestResponse => $this->postJson("/collections/{$item->collection_id}/fields/{$fields[$name]}/convert", ['type' => 'textarea', 'dry_run' => true]);
    $tool = fn (string $name): string => (string) (new ManageCollections)->handle(new ToolRequest(['action' => 'convert_field', 'field_id' => $fields[$name], 'type' => 'textarea', 'dry_run' => true]));

    $convert('title')->assertForbidden();
    expect($tool('title'))->toStartWith('Error:')->not->toContain(HIDDEN_VALUE)
        ->and($tool('summary'))->toContain('Public summary');
    $convert('summary')->assertOk();

    CollectionPermission::query()->get()->each->update(['rules' => ['item_filter' => ['logic' => 'and', 'rules' => [['field' => 'summary', 'operator' => 'equals', 'value' => 'x']]]]]);
    app(CollectionPermissionGuardService::class)->forget($this->role->id);
    $convert('summary')->assertForbidden();
});
